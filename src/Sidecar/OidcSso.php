<?php
/**
 * Sidecar\OidcSso — "Sign in with Tiknix": a second way into a sidecar, through the identity
 * provider (auth.tiknix.com, OpenID Connect) instead of core's launch link.
 *
 * OPT-IN. A sidecar gets it by extending this instead of Sso in its controls/Sso.php, giving
 * itself an [auth] section, and loading the tiknix/auth-client package. Core's launch
 * (/sso/consume) keeps working unchanged beside it.
 *
 *   /sso/tiknix        send the browser to the provider (?to=/path comes back afterwards)
 *   /sso/callback      the provider's answer: who it is, checked; then the session
 *   /sso/backchannel   POST from the provider, server to server: a session ended somewhere
 *   /sso/logout        signs out here AND at the provider when the session came from it
 *
 * [auth]
 *   issuer        = "https://auth.tiknix.com"
 *   client_id     = "app_…"            from the provider's Applications page; register
 *   client_secret = "…"                <baseurl>/sso/callback, post-logout <baseurl>/ and
 *                                      back-channel <baseurl>/sso/backchannel there
 *   acr           = "urn:tiknix:acr:2fa"   optional: refuse a sign-in weaker than this
 *
 * WHO IS IT HERE. The provider says who the person is (a permanent `sub`); a sidecar's members
 * are core's. The sidecar keeps the pairing in its own table (`authlink`: sub, member_ref):
 *   1. a pairing exists                          → that core member
 *   2. this browser arrived through core's launch within the last LINK_WINDOW seconds
 *                                                → pair that member with this sub (both proven, by one browser)
 *   3. the provider vouches for the email address and exactly one core member has it → pair them
 *   otherwise refused: an email the provider has not proven links nothing.
 * A SIDECAR'S CONTROLLERS MUST ASK ITS OWN CLASS for the session — `\app\Sso::session()`, not
 * `\app\Sidecar\Sso::session()`: only the former ends a session the provider has signed out.
 *
 * Whatever the route, the member is re-checked against core (active, feature grant) exactly
 * as /sso/consume does, and the session it sets has the same shape plus an `auth` entry.
 */

namespace app\Sidecar;

use \Flight as Flight;
use app\Bean;
use Tiknix\Auth\AuthException;
use Tiknix\Auth\Client;
use Tiknix\Auth\Config;
use Tiknix\Auth\EndedSessions;

class OidcSso extends Sso {

    /** A core-launched session may be paired with a provider identity this long after the launch. */
    public const LINK_WINDOW = 600;

    /** GET /sso/tiknix */
    public function tiknix($params = []) {
        $opt = [];
        $to = (string) (Flight::request()->query->to ?? '');
        if ($to !== '' && preg_match('#^/(?![/\\\\])[^\s]*$#D', $to)) $opt['returnTo'] = $to;
        $acr = (string) (Flight::get('auth.acr') ?? '');
        if ($acr !== '') $opt['acr'] = $acr;
        Flight::redirect(self::client()->authorizeUrl($opt));
    }

    /** GET /sso/callback */
    public function callback($params = []) {
        $name = Kernel::name();
        $log = Flight::get('log');
        try {
            $who = self::client()->callback(Flight::request()->query->getData());
        } catch (AuthException $e) {
            $log?->warning("{$name}: sign-in through the provider did not complete", ['error' => $e->error, 'detail' => $e->getMessage()]);
            $this->deny($e->error === 'access_denied' ? 'Sign-in was cancelled.'
                : ($e->error === 'unmet_authentication_requirements' ? 'This page needs a stronger sign-in (a passkey or a second step).' : 'Sign-in did not complete. Please try again.'));
            return;
        }

        $core = Kernel::coreDb();
        if (!$core) { $this->deny('This plugin cannot reach the core directory right now.'); return; }
        $access = new Access($core);

        $memberId = $this->memberFor($who->sub, $who->emailIsProven() ? $who->email : '', $core);
        if ($memberId === null) return;                      // refused, and said why

        $member = $access->memberIfActive($memberId);
        if (!$member) { $this->deny('Your account is not active.'); return; }
        $feature = (string) (Flight::get('sidecar.feature') ?? $name);
        if (!$access->featureEnabled($memberId, $feature)) { $this->deny('This feature is not enabled for your account.'); return; }

        // The project this browser was already working on (a core launch) is kept; a sign-in
        // that starts here has none, and Sso::project() sends such a member to core to choose.
        $had = parent::session();
        $keep = ($had && (int) ($had['member_id'] ?? 0) === $memberId) ? $had : [];
        session_regenerate_id(true);
        $_SESSION[$name] = [
            'member_id'  => $memberId,
            'level'      => (int) $member['level'],
            'email'      => (string) $member['email'],
            'checked_at' => (int) ($keep['checked_at'] ?? time()),
            'instance'   => (int) ($keep['instance'] ?? 0),
            'slug'       => (string) ($keep['slug'] ?? ''),
            'auth'       => ['sub' => $who->sub, 'sid' => $who->sid, 'acr' => $who->acr, 'auth_time' => $who->authTime, 'id_token' => $who->idToken],
        ];
        Flight::redirect($who->returnTo !== '' ? $who->returnTo : (string) (Flight::get('sidecar.landing') ?? '/'));
    }

    /** POST /sso/backchannel — no cookie, no CSRF token: the provider's signature is what is trusted. */
    public function backchannel($params = []) {
        if (Flight::request()->method !== 'POST') { Flight::halt(405, 'POST only'); return; }
        $status = self::client()->backchannelLogout(Flight::request()->data->getData(), self::endedSessions());
        Flight::response()->status($status)->header('Cache-Control', 'no-store')->write('');
    }

    /** GET /sso/logout */
    public function logout($params = []) {
        $s = $_SESSION[Kernel::name()] ?? null;
        $idToken = is_array($s) ? (string) ($s['auth']['id_token'] ?? '') : '';
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
        Flight::redirect($idToken !== '' ? self::client()->logoutUrl($idToken) : '/');
    }

    /** The current session, or null — also null once the provider has said its session is over. */
    public static function session(): ?array {
        $s = parent::session();
        $sid = is_array($s) ? (string) ($s['auth']['sid'] ?? '') : '';
        if ($sid !== '' && self::endedSessions()->ended($sid)) {
            unset($_SESSION[Kernel::name()]);
            return null;
        }
        return $s;
    }

    /** Is "Sign in with Tiknix" set up on this sidecar? For a view deciding whether to show its link. */
    public static function configured(): bool {
        return (string) (Flight::get('auth.client_id') ?? '') !== '';
    }

    /** The core member for this provider identity, pairing them when the rules allow; null after deny(). */
    private function memberFor(string $sub, string $provenEmail, \PDO $core): ?int {
        $name = Kernel::name();
        $log = Flight::get('log');
        $link = Bean::findOne('authlink', 'sub = ?', [$sub]);
        $had = parent::session();
        $launched = ($had && empty($had['auth']) && time() - (int) ($had['checked_at'] ?? 0) <= self::LINK_WINDOW) ? (int) ($had['member_id'] ?? 0) : 0;

        if ($link && $link->id) {
            if ($launched > 0 && $launched !== (int) $link->memberRef) {
                $log?->warning("{$name}: a provider identity paired with member {$link->memberRef} was presented in member {$launched}'s session");
                $this->deny('This Tiknix sign-in belongs to a different account here.');
                return null;
            }
            return (int) $link->memberRef;
        }

        $memberId = $launched;
        $how = 'a core launch in the same browser';
        if ($memberId === 0 && $provenEmail !== '') {
            $st = $core->prepare('SELECT id FROM member WHERE lower(email) = lower(?) LIMIT 2');
            $st->execute([$provenEmail]);
            $ids = $st->fetchAll(\PDO::FETCH_COLUMN);
            if (count($ids) === 1) { $memberId = (int) $ids[0]; $how = 'an email address the provider has proven'; }
        }
        if ($memberId === 0) {
            $coreUrl = rtrim((string) (Flight::get('sidecar.core_url') ?? ''), '/');
            $this->deny('This Tiknix sign-in is not connected to an account here yet. Open ' . (string) (Flight::get('app.name') ?? 'this page')
                . ' from ' . ($coreUrl !== '' ? preg_replace('#^https?://#', '', $coreUrl) : 'your dashboard') . ' once, then choose "Connect Tiknix sign-in".');
            return null;
        }
        if (Bean::findOne('authlink', 'member_ref = ?', [$memberId])) {
            $log?->warning("{$name}: member {$memberId} is already paired with another provider identity; a second was refused");
            $this->deny('This account is already connected to a different Tiknix sign-in.');
            return null;
        }
        $link = Bean::dispense('authlink');
        $link->sub = $sub;
        $link->memberRef = $memberId;
        $link->how = $how;
        $link->createdAt = date('Y-m-d H:i:s');
        Bean::store($link);
        $log?->notice("{$name}: member {$memberId} paired with a provider identity", ['by' => $how]);
        return $memberId;
    }

    private static function dataDir(): string {
        $dir = rtrim((string) Flight::get('sidecar.root'), '/') . '/data/auth';
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) throw new \RuntimeException("Sidecar\\OidcSso: cannot create {$dir}.");
        return $dir;
    }

    private static function endedSessions(): EndedSessions {
        self::needPackage();
        return new EndedSessions(self::dataDir());
    }

    private static function client(): Client {
        self::needPackage();
        $get = function (string $k): string {
            $v = (string) (Flight::get("auth.{$k}") ?? '');
            if ($v === '') throw new \RuntimeException("Sidecar\\OidcSso: [auth] {$k} is not set in this sidecar's conf/config.ini.");
            return $v;
        };
        $base = rtrim((string) (Flight::get('app.baseurl') ?? ''), '/');
        if ($base === '') throw new \RuntimeException("Sidecar\\OidcSso: [app] baseurl is not set in this sidecar's conf/config.ini.");
        return new Client(new Config($get('issuer'), $get('client_id'), $get('client_secret'), $base . '/sso/callback', self::dataDir(), $base . '/', sessionKey: Kernel::name() . '_auth_pending'));
    }

    private static function needPackage(): void {
        if (!class_exists(Client::class)) throw new \RuntimeException('Sidecar\\OidcSso: the tiknix/auth-client package is not loaded. Require it in the sidecar\'s own composer.json and load its vendor/autoload.php in public/index.php.');
    }
}
