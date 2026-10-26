<?php
/**
 * Sidecar\Kernel — the shared bootstrap for every sidecar plugin (explorer, store,
 * future integrations). A plugin's public/index.php is just:
 *
 *     require '<core>/lib/Sidecar/Kernel.php';   // or via the sidecar autoloader
 *     app\Sidecar\Kernel::guard(['', 'sso', 'shop', 'index', 'error']);   // allowlist
 *     (new app\Sidecar\Kernel(dirname(__DIR__), ['index'=>'Index','sso'=>'Sso',...]))->run();
 *
 * It: reuses core's vendor + shared classes via a sidecar-FIRST autoloader (the
 * precedence fix — Composer prepends itself, so ours must register AFTER it), opens
 * its own sqlite (sessions/nonces/plugin data) plus a read-only handle to core,
 * starts a session, and registers an allowlisted catch-all route to the plugin's
 * OWN controllers (never core's defaultRoute, whose security check rejects foreign
 * controls/). `build` is forced false so no route ever auto-provisions permissions.
 *
 * Config contract — the plugin's conf/config.ini has a `[sidecar]` section:
 *   name, feature, core_root, core_url, sso_secret
 * plus the usual [app] (baseurl, session_name) and [database] (own sqlite).
 */

namespace app\Sidecar;

use \Flight as Flight;
use RedBeanPHP\R;

class Kernel {

    private array $config;
    private string $coreRoot;

    /**
     * @param string $root     the plugin app root (dirname of public/)
     * @param array  $routeMap first-url-segment => controller class (in app\ namespace)
     * @param string $configFile relative to $root
     */
    public function __construct(private string $root, private array $routeMap, string $configFile = 'conf/config.ini') {
        $this->config   = @parse_ini_file($this->root . '/' . $configFile, true) ?: [];
        $this->coreRoot = rtrim((string) ($this->config['sidecar']['core_root'] ?? '/var/www/html/default/tiknix'), '/');

        // ORDER MATTERS: Composer registers with prepend=true, so require it FIRST,
        // then prepend ours — ours then wins for plugin classes (app\Index, …) while
        // core classes (BaseControls\Control, Bean, …) fall through.
        require $this->coreRoot . '/vendor/autoload.php';
        $this->registerAutoloader();
        // LEVELS, CLASS_NAMESPACE, Flight maps. A core built on the tiknix runtime package keeps
        // them in the package (its functions.php is Composer's "files" autoload, already loaded
        // by the require above); a core with them in its own lib/ loads them from there.
        $flightMap = null;
        foreach ([$this->coreRoot . '/lib/FlightMap.php', $this->coreRoot . '/vendor/tiknix/runtime/lib/FlightMap.php'] as $f) {
            if (is_file($f)) { $flightMap = $f; break; }
        }
        if ($flightMap === null) throw new \RuntimeException("sidecar: no FlightMap.php in {$this->coreRoot}/lib or its tiknix runtime package — is [sidecar] core_root right?");
        // Members live in core's database, not the sidecar's: the lookups FlightMap makes while
        // it loads (SYSTEM_ADMIN_ID, PUBLIC_USER_ID) go there, through core's CoreDb. The
        // sidecar's own database is connected first, so CoreDb has one to return to.
        $this->connectDb();
        Flight::set('sidecar.core_root', $this->coreRoot);   // CoreDb finds core's database through it
        if (class_exists('\\app\\CoreDb')) Flight::set('registry.with', fn(callable $f) => \app\CoreDb::with($f));
        require_once $flightMap;
        if (is_file($this->coreRoot . '/lib/functions.php')) require_once $this->coreRoot . '/lib/functions.php';   // is_control_plane(), h(), …

        $this->flattenConfig();
        $this->startSession();

        Flight::set('flight.views.path', $this->root . '/views');
        Flight::set('build', false);
        Flight::set('sidecar.root', $this->root);
        Flight::set('sidecar.core_root', $this->coreRoot);
        $this->installLogger();
        $this->installFirehose();
        $this->registerRoutes();
    }

    public function run(): void { Flight::start(); }

    /** The plugin name (aud + feature key namespace), from [sidecar] name. */
    public static function name(): string { return (string) (Flight::get('sidecar.name') ?? 'sidecar'); }

    /**
     * HARD ALLOWLIST GATE — call from public/index.php BEFORE the Kernel loads. This
     * framework defaults an undefined route to PUBLIC, so on a core-reusing clone
     * deny must be ACTIVE. 403s any first path segment not in $allow, pre-dispatch.
     */
    public static function guard(array $allow): void {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $seg  = strtolower(explode('/', trim($path, '/'))[0] ?? '');
        if (!in_array($seg, $allow, true)) {
            http_response_code(403);
            header('Content-Type: text/plain');
            exit("Not available on this sidecar.\n");
        }
    }

    /** Read-only PDO handle to CORE's SQLite db (identity + ownership scoping). */
    public static function coreDb(): ?\PDO {
        $root = rtrim((string) (Flight::get('sidecar.core_root') ?: ''), '/');
        $ini  = @parse_ini_file("$root/conf/config.ini", true) ?: [];
        $path = $ini['database']['path'] ?? '';
        if (($ini['database']['type'] ?? '') !== 'sqlite' || $path === '') return null;
        $abs = $path[0] === '/' ? $path : "$root/$path";
        if (!is_file($abs)) return null;
        try {
            $pdo = new \PDO('sqlite:' . $abs);
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
            return $pdo;   // read-only by convention: a sidecar never writes core
        } catch (\Throwable $e) { return null; }
    }

    // --- internals ----------------------------------------------------------

    /** app\* classes resolve from the PLUGIN tree first; unresolved fall to core. */
    private function registerAutoloader(): void {
        $root = $this->root;
        spl_autoload_register(function (string $class) use ($root): void {
            if (strncmp($class, 'app\\', 4) !== 0) return;
            foreach (self::candidatePaths($class) as $rel) {
                $f = "$root/$rel";
                if (is_file($f)) { require $f; return; }
            }
        }, true, true);   // prepend so the plugin wins over composer's core PSR-4
    }

    private static function candidatePaths(string $class): array {
        if (strncmp($class, 'app\\mcptools\\', 13) === 0)
            return ['mcptools/' . str_replace('\\', '/', substr($class, 13)) . '.php'];
        if (strncmp($class, 'app\\BaseControls\\', 17) === 0)
            return ['controls/BaseControls/' . str_replace('\\', '/', substr($class, 17)) . '.php'];
        if (strncmp($class, 'app\\services\\', 13) === 0)
            return ['services/' . str_replace('\\', '/', substr($class, 13)) . '.php'];
        $tail = str_replace('\\', '/', substr($class, 4)) . '.php';
        return ["controls/$tail", "lib/$tail"];
    }

    private function flattenConfig(): void {
        foreach ($this->config as $section => $values) {
            if (is_array($values)) foreach ($values as $k => $v) Flight::set("{$section}.{$k}", $v);
            else Flight::set($section, $values);
        }
    }

    private function connectDb(): void {
        $db  = $this->config['database']['path'] ?? 'data/sidecar.db';
        $abs = $db[0] === '/' ? $db : $this->root . '/' . $db;
        @mkdir(dirname($abs), 0775, true);
        if (!R::hasDatabase('default')) {
            R::setup('sqlite:' . $abs);
            R::freeze(false);   // fluid: auto-create the plugin's own tables
        }
    }

    private function startSession(): void {
        if (session_status() === PHP_SESSION_NONE) {
            session_name((string) ($this->config['app']['session_name'] ?? 'SIDECAR_SESSION'));
            // A plugin that spans subdomains (e.g. <store>.shop.tiknix.com) sets
            // [app] cookie_domain = .shop.tiknix.com so ONE SSO session covers them
            // all. Only apply it when the REQUEST host actually belongs to that domain
            // — otherwise (localhost/dev, an unrelated host) fall back to a host-only
            // cookie so sessions still work.
            $cookieDomain = (string) ($this->config['app']['cookie_domain'] ?? '');
            $host = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
            $bare = ltrim($cookieDomain, '.');

            /* Secure / HttpOnly / SameSite are set on EVERY sidecar session, not only when a
               cookie_domain is configured. This block used to live inside the domain branch,
               so sidecars without a cross-subdomain domain (workbench, explorer, publisher,
               pipelines) fell through to session_start() with PHP defaults — no Secure, no
               SameSite, readable to JS. The DOMAIN is the only conditional part (a shared
               parent for SSO across subdomains); the hardening is unconditional. */
            $secure = !str_starts_with((string) ($this->config['app']['baseurl'] ?? ''), 'http://');
            $params = ['path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax'];
            if ($cookieDomain !== '' && $host !== '' && ($host === $bare || str_ends_with($host, '.' . $bare))) {
                $params['domain'] = $cookieDomain;
            }
            session_set_cookie_params($params);
            session_start();
        }
    }

    /**
     * Real file logger — Monolog RotatingFileHandler into the sidecar's OWN logs/app.log
     * (same format as core's), so a sidecar's errors are captured on disk like tiknix's.
     * [logging] file/level override the defaults. Falls back to an error_log stub if
     * Monolog isn't on the classpath.
     */
    private function installLogger(): void {
        $name  = self::name();
        $rel   = (string) ($this->config['logging']['file'] ?? 'logs/app.log');
        $file  = ($rel[0] ?? '') === '/' ? $rel : $this->root . '/' . $rel;
        $level = strtoupper((string) ($this->config['logging']['level'] ?? 'DEBUG'));
        if (class_exists('\Monolog\Logger') && class_exists('\Monolog\Handler\RotatingFileHandler')) {
            try {
                @mkdir(dirname($file), 0775, true);
                $log     = new \Monolog\Logger($name);
                $handler = new \Monolog\Handler\RotatingFileHandler($file, 30, constant('\Monolog\Logger::' . $level));
                $handler->setFormatter(new \Monolog\Formatter\LineFormatter(
                    "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n", 'Y-m-d H:i:s', true, true));
                $log->pushHandler($handler);
                Flight::set('log', $log);
                return;
            } catch (\Throwable $e) { /* fall through to the stub */ }
        }
        Flight::set('log', new class($name) {
            public function __construct(private string $n) {}
            public function __call($m, $a) {
                if (in_array($m, ['error', 'critical', 'alert', 'emergency'], true)) {
                    error_log("[{$this->n}] " . (is_string($a[0] ?? null) ? $a[0] : json_encode($a[0] ?? null)));
                }
            }
        });
    }

    /**
     * Wire firehose reporting. The ingest URL + shared key are DERIVED from CORE's config
     * (same host, known core_root), so no sidecar needs its own firehose secret. Opt out
     * with [firehose] report = false. Registers the fatal hook; controller throws are
     * captured by registerRoutes(). The instance tag derives from the sidecar's baseurl
     * host (e.g. "workbench.tiknix").
     */
    private function installFirehose(): void {
        if (isset($this->config['firehose']['report'])
            && !filter_var($this->config['firehose']['report'], FILTER_VALIDATE_BOOLEAN)) return;
        $coreUrl   = rtrim((string) ($this->config['sidecar']['core_url'] ?? ''), '/');
        $coreCfg   = @parse_ini_file($this->coreRoot . '/conf/config.ini', true) ?: [];
        $ingestKey = (string) ($coreCfg['firehose']['ingest_key'] ?? '');
        if ($coreUrl === '' || $ingestKey === '') return;   // core not provisioned for firehose
        Flight::set('firehose.ingest_url', $coreUrl . '/firehose/report');
        Flight::set('firehose.api_key', $ingestKey);
        Flight::set('firehose.role', 'live');
        Flight::set('firehose.report', true);
        ErrorReporter::register();
    }

    /**
     * Allowlisted catch-all in core's defaultRoute shape (proven to match), dispatching
     * ONLY to the plugin's own controllers via $routeMap. Defense-in-depth with guard().
     */
    /**
     * A signed-in member who opens a page of an EMBEDDED sidecar ([sidecar] embedded = true)
     * directly — a bookmark, a typed URL, a link opened in a new tab — goes back through core:
     * core's /sidecar/app/<name> puts the page in the shell (the left nav) and its launch tells
     * the sidecar which project THIS browser has selected in core. Opened directly, the sidecar
     * kept the project of whatever launch came last, and disagreed with core's nav and /projects.
     *
     * Only a top-level page load (Sec-Fetch-Dest: document — the same page inside core's frame
     * says "iframe"), only GET, never the SSO hand-off itself, never a visitor without a session
     * (public pages stay public). A browser that sends no Sec-Fetch-Dest is let through.
     *
     * A sidecar with pages that are for ANYONE — an unsubscribe page reached from an email, a
     * tracked link — names their first segments in [sidecar] public (comma-separated): a member
     * who happens to hold a session here must land on that page itself, not on core's shell.
     */
    private static function enterThroughCore(string $class): bool {
        if (!Flight::get('sidecar.embedded')) return false;
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return false;
        if (strtolower($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '') !== 'document') return false;
        $public = array_filter(array_map('trim', explode(',', strtolower((string) (Flight::get('sidecar.public') ?? '')))));
        if (strtolower($class) === 'sso' || in_array(strtolower($class), $public, true) || Sso::session() === null) return false;
        $core = rtrim((string) (Flight::get('sidecar.core_url') ?? ''), '/');
        if ($core === '') return false;
        $to = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        Flight::redirect($core . '/sidecar/app/' . rawurlencode(self::name()) . '?to=' . rawurlencode($to));
        return true;
    }

    private function registerRoutes(): void {
        $map = $this->routeMap;
        Flight::route('/(@class(/@method(/@op(/@opid(/.*?)))))',
            function ($class = null, $method = null, $op = null, $opid = null, $route = null) use ($map) {
                if (self::enterThroughCore((string) $class)) return;
                $class  = strtolower($class ?: 'index');
                $raw    = (string) ($method ?: 'index');
                $method = preg_replace('/[^a-z0-9]/i', '', $raw) ?: 'index';
                $c = $map[$class] ?? null;
                if (!$c) { Flight::notFound(); return; }
                $fq = 'app\\' . $c;
                if (!class_exists($fq)) { Flight::notFound(); return; }
                $inst   = new $fq();
                $params = ['operation' => (object) ['name' => $op, 'type' => $opid], 'route' => $route];
                if (method_exists($inst, 'setRouteParams')) $inst->setRouteParams($params);
                // Public method wins; else a controller may opt into catching unknown
                // sub-segments with _fallback (public storefront /shop/<slug>, etc.).
                try {
                    if (method_exists($inst, $method) && (new \ReflectionMethod($inst, $method))->isPublic()) {
                        $inst->$method($params); return;
                    }
                    if (method_exists($inst, '_fallback')) { $inst->_fallback($raw, $params); return; }
                } catch (\Throwable $e) {
                    ErrorReporter::capture($e, 'controller', ['class' => $c, 'method' => $method]);
                    throw $e;   // capture() logged + reported; let Flight render its error page
                }
                Flight::notFound();
            });
    }
}
