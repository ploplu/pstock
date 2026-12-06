<?php
declare(strict_types=1);

/*
 * Updates the program files of this installation from GitHub (config 'updater').
 *
 *  - zip mode (installation unpacked by installer/polstock-install.php or copied, no .git folder): downloads
 *    the source archive of the configured ref ('release' = newest published release) through the GitHub API,
 *    writes only program files (never data/, config.local.php or the data_dir), deletes files the new version
 *    no longer has, and keeps a backup of every replaced file (data_dir/update/backups) that "rollback" restores.
 *    Locally changed server files (.htaccess, config.php) are kept; the new version is written beside them as *.new.
 *  - git mode (installation is a git checkout): "git pull --ff-only" (command line only).
 *
 * The database upgrades itself on the next request (lib/db.php). Used by Admin → Update and tools/update.php.
 * State lives in data_dir/update: state.json (installed commit + file manifest), check.json (last check).
 */

final class UpdateError extends RuntimeException
{
}

/** Minimal GitHub REST client: resolve a ref to a commit, compare commits, read a file, download an archive. */
final class GitHubRepo
{
    /** @param ?\Closure(string $url, list<string> $headers): array{0:int,1:string} $transport for tests; default github_get() */
    public function __construct(private readonly string $repo, private readonly string $token = '', private readonly ?\Closure $transport = null)
    {
        if (!preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~', $repo)) {
            throw new UpdateError("Invalid repository \"$repo\" (expected owner/name).");
        }
    }

    public function repo(): string
    {
        return $this->repo;
    }

    /**
     * Commit a ref points to. $ref: branch, tag, commit or "release" (newest published release).
     * @return array{ref:string,sha:string,date:string,message:string}
     */
    public function resolve(string $ref): array
    {
        if ($ref === 'release') {
            $ref = (string)($this->json('/releases/latest')['tag_name'] ?? '');
            if ($ref === '') {
                throw new UpdateError('The repository has no published release.');
            }
        }
        $c = $this->json('/commits/' . rawurlencode($ref));
        $sha = (string)($c['sha'] ?? '');
        if (!preg_match('/^[0-9a-f]{40}(?:[0-9a-f]{24})?$/', $sha)) {
            throw new UpdateError("GitHub returned no commit for \"$ref\".");
        }
        return ['ref' => $ref, 'sha' => $sha, 'date' => (string)($c['commit']['committer']['date'] ?? ''),
            'message' => self::firstLine((string)($c['commit']['message'] ?? ''))];
    }

    /** @return array{ahead:int,commits:list<array{sha:string,date:string,message:string}>} commits newest first */
    public function compare(string $base, string $head): array
    {
        $r = $this->json('/compare/' . rawurlencode($base) . '...' . rawurlencode($head) . '?per_page=100');
        $commits = [];
        foreach ((array)($r['commits'] ?? []) as $c) {
            $commits[] = ['sha' => (string)($c['sha'] ?? ''), 'date' => (string)($c['commit']['committer']['date'] ?? ''),
                'message' => self::firstLine((string)($c['commit']['message'] ?? ''))];
        }
        return ['ahead' => (int)($r['ahead_by'] ?? count($commits)), 'commits' => array_reverse($commits)];
    }

    public function file(string $path, string $sha): string
    {
        [$status, $body] = $this->request('/contents/' . rawurlencode($path) . '?ref=' . rawurlencode($sha), 'application/vnd.github.raw+json');
        if ($status !== 200) {
            throw new UpdateError($this->errorText($status, $body, $path));
        }
        return $body;
    }

    /** ZIP of the repository at a commit (one top-level folder "owner-repo-sha/"). */
    public function zipball(string $sha): string
    {
        [$status, $body] = $this->request('/zipball/' . rawurlencode($sha), 'application/vnd.github+json');
        if ($status !== 200 || !str_starts_with($body, 'PK')) {
            throw new UpdateError($this->errorText($status, $body, 'download'));
        }
        return $body;
    }

    private function json(string $path): array
    {
        [$status, $body] = $this->request($path, 'application/vnd.github+json');
        $data = json_decode($body, true);
        if ($status !== 200 || !is_array($data)) {
            throw new UpdateError($this->errorText($status, $body, $path));
        }
        return $data;
    }

    /** @return array{0:int,1:string} */
    private function request(string $path, string $accept): array
    {
        $headers = ['Accept: ' . $accept, 'User-Agent: polstock-updater', 'X-GitHub-Api-Version: 2022-11-28'];
        if ($this->token !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }
        return ($this->transport ?? github_get(...))('https://api.github.com/repos/' . $this->repo . $path, $headers);
    }

    private function errorText(int $status, string $body, string $what): string
    {
        $msg = (string)(json_decode($body, true)['message'] ?? '');
        return match (true) {
            $status === 0 => "Cannot reach GitHub: $body",
            $status === 401 => 'GitHub rejected the token (401) — check updater.token / POLSTOCK_GITHUB_TOKEN.',
            $status === 404 && $this->token === '' => "Not found on GitHub (404): {$this->repo} $what. For a private repository set updater.token.",
            $status === 404 => "Not found on GitHub (404): {$this->repo} $what.",
            $status === 403 || $status === 429 => "GitHub refused the request ($status): $msg — try again later.",
            default => "GitHub error $status" . ($msg !== '' ? ": $msg" : ''),
        };
    }

    private static function firstLine(string $s): string
    {
        return trim(strtok($s, "\n") ?: '');
    }
}

/**
 * HTTPS GET that follows redirects itself: downloads go to other hosts (codeload.github.com) with
 * signed URLs, and the token must not be sent there. Status 0 = network error (body = message).
 * @return array{0:int,1:string}
 */
function github_get(string $url, array $headers): array
{
    $host = parse_url($url, PHP_URL_HOST);
    for ($hop = 0; $hop < 6; $hop++) {
        if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
            return [0, "refusing a non-HTTPS URL: $url"];
        }
        if (parse_url($url, PHP_URL_HOST) !== $host) {
            $headers = array_values(array_filter($headers, fn($h) => stripos($h, 'Authorization:') !== 0));
        }
        $location = '';
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 300,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$location): int {
                    if (stripos($line, 'Location:') === 0) {
                        $location = trim(substr($line, 9));
                    }
                    return strlen($line);
                },
            ]);
            $body = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($body === false) {
                return [0, $err];
            }
        } else {
            $ctx = stream_context_create(['http' => ['header' => implode("\r\n", $headers), 'ignore_errors' => true,
                'timeout' => 300, 'follow_location' => 0]]);
            $body = @file_get_contents($url, false, $ctx);
            if ($body === false) {
                return [0, (string)(error_get_last()['message'] ?? 'request failed (is the openssl extension enabled?)')];
            }
            $status = 0;
            foreach ($http_response_header ?? [] as $h) {
                if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) {
                    $status = (int)$m[1];
                } elseif (stripos($h, 'Location:') === 0) {
                    $location = trim(substr($h, 9));
                }
            }
        }
        if ($status >= 300 && $status < 400 && $location !== '') {
            $url = str_starts_with($location, '/') ? 'https://' . parse_url($url, PHP_URL_HOST) . $location : $location;
            continue;
        }
        return [$status, (string)$body];
    }
    return [0, 'too many redirects'];
}

final class Updater
{
    /** Server files installations often adapt: a locally changed copy is kept, the new one written as *.new */
    public const KEEP_LOCAL = ['.htaccess', 'data/.htaccess', 'config.php'];
    /** Never written or deleted */
    private const NEVER = ['config.local.php', '.maintenance'];
    private const NEVER_PREFIX = ['data/', '.git/', '.github/', '.idea/', 'installer/'];
    private const BACKUP_META = '.polstock-backup.json';

    private readonly GitHubRepo $github;
    private readonly string $stateDir;

    /** @param \Closure(string):void|null $log */
    public function __construct(private readonly string $root, string $dataDir, private readonly array $options, private readonly ?\Closure $log = null,
                                ?GitHubRepo $github = null)
    {
        $token = (string)($options['token'] ?? '') ?: (string)(getenv('POLSTOCK_GITHUB_TOKEN') ?: '');
        $this->github = $github ?? new GitHubRepo((string)($options['repo'] ?? ''), $token);
        $this->stateDir = rtrim($dataDir, '/\\') . '/update';
    }

    public static function fromConfig(?\Closure $log = null): self
    {
        return new self(APP_DIR, data_dir(), (array)(cfg('updater') ?? []), $log);
    }

    public function repo(): string
    {
        return $this->github->repo();
    }

    public function ref(): string
    {
        return (string)($this->options['ref'] ?? 'release') ?: 'release';
    }

    public function isGitCheckout(): bool
    {
        return file_exists($this->root . '/.git');
    }

    /** @return array{mode:string,version:string,sha:?string,ref:?string,installed_at:?string} */
    public function installed(): array
    {
        $version = trim((string)@file_get_contents($this->root . '/VERSION')) ?: '?';
        if ($this->isGitCheckout()) {
            $sha = $this->gitOut('rev-parse HEAD');
            $branch = $this->gitOut('rev-parse --abbrev-ref HEAD');
            return ['mode' => 'git', 'version' => $version, 'sha' => preg_match('/^[0-9a-f]{40}(?:[0-9a-f]{24})?$/', (string)$sha) ? $sha : null,
                'ref' => $branch, 'installed_at' => null];
        }
        $s = $this->state();
        return ['mode' => 'zip', 'version' => $version, 'sha' => $s['sha'] ?? null, 'ref' => $s['ref'] ?? null,
            'installed_at' => $s['installed_at'] ?? null];
    }

    /** Asks GitHub for the newest version and remembers the answer (shown in Admin → Update). */
    public function check(): array
    {
        $inst = $this->installed();
        $latest = $this->github->resolve($this->ref());
        try {
            $latest['version'] = trim($this->github->file('VERSION', $latest['sha']));
        } catch (UpdateError) {
            $latest['version'] = null;
        }
        $r = ['checked_at' => date('Y-m-d H:i'), 'installed' => $inst, 'latest' => $latest,
            'available' => $inst['sha'] !== $latest['sha'], 'commits' => []];
        if ($inst['sha'] !== null && $r['available']) {
            try {
                $cmp = $this->github->compare($inst['sha'], $latest['sha']);
                $r['commits'] = $cmp['commits'];
                $r['available'] = $cmp['ahead'] > 0;   // the installed copy may be newer (unpushed commits)
            } catch (UpdateError) {
                // installed commit unknown to GitHub → treat as "update available"
            }
        }
        $this->writeFile($this->stateDir . '/check.json', json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $r;
    }

    public function lastCheck(): ?array
    {
        $d = json_decode((string)@file_get_contents($this->stateDir . '/check.json'), true);
        return is_array($d) ? $d : null;
    }

    /**
     * Installs the newest version of the configured ref.
     * @return array{mode:string,from:?string,to:string,version:?string,up_to_date:bool,dry_run:bool,added:list<string>,changed:list<string>,deleted:list<string>,kept:list<string>,backup:?string,commits?:list<string>}
     */
    public function update(bool $dryRun = false, bool $force = false): array
    {
        if ($this->isGitCheckout()) {
            return $this->gitUpdate($dryRun);
        }
        $lock = $this->lock();
        $archive = null;
        try {
            $state = $this->state();
            $latest = $this->github->resolve($this->ref());
            $report = ['mode' => 'zip', 'from' => $state['sha'] ?? null, 'to' => $latest['sha'], 'version' => null,
                'version_from' => trim((string)@file_get_contents($this->root . '/VERSION')),
                'up_to_date' => false, 'dry_run' => $dryRun, 'added' => [], 'changed' => [], 'deleted' => [], 'kept' => [], 'backup' => null];
            if (!$force && ($state['sha'] ?? null) === $latest['sha']) {
                $report['up_to_date'] = true;
                return $report;
            }
            @set_time_limit(600);
            $this->log(sprintf('Downloading %s %s (%s) …', $this->repo(), $latest['ref'], substr($latest['sha'], 0, 7)));
            $archive = $this->openArchive($this->github->zipball($latest['sha']));
            $report['version'] = trim((string)$this->entry($archive, 'VERSION'));
            $plan = $this->plan($archive, $state);
            $report = array_merge($report, ['added' => $plan['add'], 'changed' => $plan['change'], 'deleted' => $plan['delete'], 'kept' => $plan['keep']]);
            if ($dryRun) {
                return $report;
            }

            $report['backup'] = $this->backup($plan, $state);
            $this->maintenance(true);
            try {
                foreach (array_merge($plan['add'], $plan['change']) as $rel) {
                    $this->writeFile($this->root . '/' . $rel, (string)$this->entry($archive, $rel));
                }
                foreach ($plan['keep'] as $rel) {
                    $this->writeFile($this->root . '/' . $rel . '.new', (string)$this->entry($archive, $rel));
                }
                foreach ($plan['delete'] as $rel) {
                    @unlink($this->root . '/' . $rel);
                    $this->removeEmptyDirs(dirname($this->root . '/' . $rel));
                }
            } catch (\Throwable $e) {
                $this->log('Update failed — restoring the previous version …');
                try {
                    $back = $this->restore($report['backup']);
                    $note = $back['failed'] === [] ? 'The previous version was restored.'
                        : 'Could not restore: ' . implode(', ', $back['failed']) . " — backup: {$report['backup']}";
                } catch (\Throwable $r) {
                    $note = 'Restoring failed too: ' . $r->getMessage() . " — backup: {$report['backup']}";
                }
                throw new UpdateError($e->getMessage() . "\n" . $note, 0, $e);
            } finally {
                $this->maintenance(false);
            }
            $this->saveState(['repo' => $this->repo(), 'ref' => $latest['ref'], 'version' => $report['version'], 'sha' => $latest['sha'],
                'date' => $latest['date'], 'message' => $latest['message'], 'installed_at' => date('Y-m-d H:i:s'), 'files' => $plan['hashes']]);
            $this->pruneBackups();
            self::resetOpcache();
            return $report;
        } finally {
            if ($archive !== null) {
                $archive['zip']->close();
                @unlink($archive['tmp']);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Restores the files replaced by the last update (zip mode). */
    public function rollback(): array
    {
        if ($this->isGitCheckout()) {
            throw new UpdateError('This installation is a git checkout — go back with "git reset --hard <commit>".');
        }
        $lock = $this->lock();
        try {
            $backups = $this->backups();
            if ($backups === []) {
                throw new UpdateError('There is no backup to restore.');
            }
            $r = $this->restore($backups[0]['file']);
            @unlink($backups[0]['file']);
            self::resetOpcache();
            return $r + ['backup' => $backups[0]['name']];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return list<array{file:string,name:string,time:int}> newest first */
    public function backups(): array
    {
        $out = [];
        foreach (glob($this->stateDir . '/backups/*.zip') ?: [] as $f) {
            $out[] = ['file' => $f, 'name' => basename($f), 'time' => (int)filemtime($f)];
        }
        usort($out, fn($a, $b) => strcmp($b['name'], $a['name']));
        return $out;
    }

    /** Whether updates may be installed from the browser, and what stands in the way. @return list<string> problems */
    public function webProblems(): array
    {
        $p = [];
        if (!($this->options['web'] ?? true)) {
            $p[] = "installing from the browser is switched off ('updater' → 'web' in config.local.php)";
        }
        if ($this->isGitCheckout()) {
            $p[] = 'this installation is a git checkout — update it with "git pull" or "php tools/update.php" on the server';
        }
        if (!class_exists(ZipArchive::class)) {
            $p[] = 'the PHP extension zip is missing';
        }
        if (!function_exists('curl_init') && !(extension_loaded('openssl') && ini_get('allow_url_fopen'))) {
            $p[] = 'PHP cannot download over HTTPS (enable the curl or openssl extension)';
        }
        foreach (['', '/lib', '/admin', '/assets', '/docs', '/lang', '/tools'] as $d) {
            if (is_dir($this->root . $d) && !is_writable($this->root . $d)) {
                $p[] = 'not writable for the web server: ' . $this->root . $d;
            }
        }
        return $p;
    }

    // ---------------------------------------------------------------- archive & plan

    /** @return array{zip:ZipArchive,tmp:string,index:array<string,int>} */
    private function openArchive(string $bytes): array
    {
        $tmp = $this->stateDir . '/download-' . bin2hex(random_bytes(4)) . '.zip';
        $this->writeFile($tmp, $bytes);
        unset($bytes);
        $zip = new ZipArchive();
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            throw new UpdateError('The downloaded archive cannot be opened.');
        }
        $prefix = null;
        $index = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            if ($name === '' || str_ends_with($name, '/')) {
                continue;
            }
            $slash = strpos($name, '/');
            $top = $slash === false ? '' : substr($name, 0, $slash + 1);
            $prefix ??= $top;
            $rel = substr($name, strlen($prefix));
            if ($top === '' || $top !== $prefix || !self::safeRel($rel)) {
                $zip->close();
                @unlink($tmp);
                throw new UpdateError("Unexpected or unsafe path in the archive: $name");
            }
            if (!self::excluded($rel)) {
                $index[$rel] = $i;
            }
        }
        ksort($index);
        if (!isset($index['lib/bootstrap.php'], $index['items.php'], $index['VERSION'])) {
            $zip->close();
            @unlink($tmp);
            throw new UpdateError('The archive is not a PolStock version — check updater.repo.');
        }
        return ['zip' => $zip, 'tmp' => $tmp, 'index' => $index];
    }

    private function entry(array $archive, string $rel): ?string
    {
        if (!isset($archive['index'][$rel])) {
            return null;
        }
        $c = $archive['zip']->getFromIndex($archive['index'][$rel]);
        if ($c === false) {
            throw new UpdateError("Cannot read $rel from the archive.");
        }
        return $c;
    }

    /** @return array{add:list<string>,change:list<string>,delete:list<string>,keep:list<string>,hashes:array<string,string>} */
    private function plan(array $archive, array $state): array
    {
        $manifest = (array)($state['files'] ?? []);
        $p = ['add' => [], 'change' => [], 'delete' => [], 'keep' => [], 'hashes' => []];
        foreach (array_keys($archive['index']) as $rel) {
            $rel = (string)$rel;
            $new = sha1((string)$this->entry($archive, $rel));
            $p['hashes'][$rel] = $new;
            $path = $this->root . '/' . $rel;
            if (!is_file($path)) {
                $p['add'][] = $rel;
                continue;
            }
            $current = sha1_file($path);
            if ($current === $new) {
                continue;
            }
            // changed locally (or no manifest to tell) → keep the local copy, write the new one beside it
            if (in_array($rel, self::KEEP_LOCAL, true) && ($manifest[$rel] ?? null) !== $current) {
                $p['keep'][] = $rel;
                continue;
            }
            $p['change'][] = $rel;
        }
        foreach ($manifest as $rel => $hash) {
            $rel = (string)$rel;
            if (isset($archive['index'][$rel]) || !self::safeRel($rel) || self::excluded($rel) || !is_file($this->root . '/' . $rel)) {
                continue;
            }
            if (in_array($rel, self::KEEP_LOCAL, true) && sha1_file($this->root . '/' . $rel) !== $hash) {
                continue;
            }
            $p['delete'][] = $rel;
        }
        return $p;
    }

    private static function safeRel(string $rel): bool
    {
        if ($rel === '' || preg_match('~[\\\\:\x00-\x1f]|^/|//~', $rel)) {
            return false;
        }
        foreach (explode('/', $rel) as $seg) {
            if ($seg === '.' || $seg === '..') {
                return false;
            }
        }
        return true;
    }

    private static function excluded(string $rel): bool
    {
        if ($rel === 'data/.htaccess') {
            return false;
        }
        if (in_array($rel, self::NEVER, true)) {
            return true;
        }
        foreach (self::NEVER_PREFIX as $p) {
            if (str_starts_with($rel, $p)) {
                return true;
            }
        }
        return false;
    }

    // ---------------------------------------------------------------- backup & restore

    private function backup(array $plan, array $state): string
    {
        $dir = $this->stateDir . '/backups';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        // the name sorts by time (microseconds: two updates within one second stay in order)
        $file = sprintf('%s/%s%06d-%s.zip', $dir, date('Ymd-His'), (int)(fmod(microtime(true), 1) * 1e6), substr((string)($state['sha'] ?? 'unknown'), 0, 7));
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new UpdateError("Cannot create the backup $file");
        }
        foreach (array_merge($plan['change'], $plan['delete']) as $rel) {
            if (!is_readable($this->root . '/' . $rel)) {
                throw new UpdateError("Cannot read $rel for the backup.");
            }
            $zip->addFile($this->root . '/' . $rel, $rel);
        }
        $zip->addFromString(self::BACKUP_META, json_encode(['created' => date('c'), 'added' => $plan['add'], 'state' => $state],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        if (!$zip->close()) {
            throw new UpdateError("Cannot write the backup $file");
        }
        return $file;
    }

    private function restore(string $file): array
    {
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) {
            throw new UpdateError("Cannot open the backup $file");
        }
        $meta = json_decode((string)$zip->getFromName(self::BACKUP_META), true);
        if (!is_array($meta)) {
            $zip->close();
            throw new UpdateError("$file is not a PolStock update backup.");
        }
        $restored = $removed = $failed = [];
        $this->maintenance(true);
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $rel = (string)$zip->getNameIndex($i);
                if ($rel === self::BACKUP_META || str_ends_with($rel, '/') || !self::safeRel($rel) || self::excluded($rel)) {
                    continue;
                }
                try {
                    $this->writeFile($this->root . '/' . $rel, (string)$zip->getFromIndex($i));
                    $restored[] = $rel;
                } catch (\RuntimeException) {
                    $failed[] = $rel;
                }
            }
            $zip->close();
            foreach ((array)($meta['added'] ?? []) as $rel) {
                $rel = (string)$rel;
                if (self::safeRel($rel) && !self::excluded($rel) && is_file($this->root . '/' . $rel)) {
                    @unlink($this->root . '/' . $rel);
                    $this->removeEmptyDirs(dirname($this->root . '/' . $rel));
                    $removed[] = $rel;
                }
            }
            $state = (array)($meta['state'] ?? []);
            $state === [] ? @unlink($this->stateDir . '/state.json') : $this->saveState($state);
        } finally {
            $this->maintenance(false);
        }
        return ['restored' => $restored, 'removed' => $removed, 'failed' => $failed, 'sha' => $state['sha'] ?? null];
    }

    private function pruneBackups(): void
    {
        foreach (array_slice($this->backups(), max(1, (int)($this->options['keep_backups'] ?? 5))) as $b) {
            @unlink($b['file']);
        }
    }

    // ---------------------------------------------------------------- git mode

    private function gitUpdate(bool $dryRun): array
    {
        $before = $this->gitOut('rev-parse HEAD');
        $report = ['mode' => 'git', 'from' => $before, 'to' => $before, 'version' => null, 'up_to_date' => false, 'dry_run' => $dryRun,
            'commits' => [], 'added' => [], 'changed' => [], 'deleted' => [], 'kept' => [], 'backup' => null];
        $this->git('fetch --quiet');
        $report['commits'] = array_values(array_filter(array_map('trim', explode("\n", $this->git('log --format="%h %s" HEAD..@{upstream}')))));
        if ($report['commits'] === []) {
            $report['up_to_date'] = true;
            return $report;
        }
        if (!$dryRun) {
            $this->git('pull --ff-only --quiet');
            $report['to'] = $this->gitOut('rev-parse HEAD');
            $report['version'] = trim((string)@file_get_contents($this->root . '/VERSION'));
            self::resetOpcache();
        }
        return $report;
    }

    private function git(string $args): string
    {
        [$code, $out] = $this->run(((string)($this->options['git'] ?? 'git') ?: 'git') . ' ' . $args);
        if ($code !== 0) {
            throw new UpdateError("git $args failed (exit $code):\n" . trim($out));
        }
        return $out;
    }

    private function gitOut(string $args): ?string
    {
        try {
            return trim($this->git($args)) ?: null;
        } catch (UpdateError) {
            return null;
        }
    }

    /** @return array{0:int,1:string} */
    private function run(string $cmd): array
    {
        if (!function_exists('proc_open')) {
            return [127, 'proc_open() is disabled on this server'];
        }
        $p = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root);
        if (!is_resource($p)) {
            return [127, "cannot run: $cmd"];
        }
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($p), $out];
    }

    // ---------------------------------------------------------------- helpers

    private function log(string $m): void
    {
        if ($this->log !== null) {
            ($this->log)($m);
        }
    }

    /** Write via a temporary file and rename, so a page never runs a half-written PHP file. */
    private function writeFile(string $path, string $content): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new UpdateError("Cannot create the folder $dir");
        }
        $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $content) === false) {
            throw new UpdateError("Cannot write $path");
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            if (@file_put_contents($path, $content) === false) {
                throw new UpdateError("Cannot write $path");
            }
        }
    }

    /** Flag file read by lib/bootstrap.php: other requests get an "updating" page while files are replaced. */
    private function maintenance(bool $on): void
    {
        $on ? @file_put_contents($this->root . '/.maintenance', date('c')) : @unlink($this->root . '/.maintenance');
    }

    private function state(): array
    {
        $d = json_decode((string)@file_get_contents($this->stateDir . '/state.json'), true);
        return is_array($d) ? $d : [];
    }

    private function saveState(array $state): void
    {
        $this->writeFile($this->stateDir . '/state.json', json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @return resource */
    private function lock()
    {
        if (!is_dir($this->stateDir)) {
            mkdir($this->stateDir, 0775, true);
        }
        $h = fopen($this->stateDir . '/update.lock', 'c');
        if ($h === false || !flock($h, LOCK_EX | LOCK_NB)) {
            throw new UpdateError('Another update is running.');
        }
        return $h;
    }

    private function removeEmptyDirs(string $dir): void
    {
        $root = rtrim(str_replace('\\', '/', $this->root), '/');
        $dir = str_replace('\\', '/', $dir);
        while (strlen($dir) > strlen($root) && str_starts_with($dir, $root . '/') && is_dir($dir) && count(scandir($dir) ?: []) === 2) {
            @rmdir($dir);
            $dir = dirname($dir);
        }
    }

    private static function resetOpcache(): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }
}
