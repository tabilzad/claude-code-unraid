<?php
/*
 * trusted-net.php: the TRUSTED_NET list (SPEC section 9).
 *
 * The guard asks before every command that reaches the network. With a
 * TRUSTED_NET list it skips that one question when it can read the whole
 * command, every destination in it is on the list, and nothing outside the
 * command can send the call somewhere else. Used by:
 *
 *   include/validate-cfg.php  refuses a bad list when the settings are saved
 *   scripts/render-policy     puts the valid entries on the guard's hook line
 *   policy/guard              ccu_net_untrusted(), once its network rule matched
 *
 * The reader is an allowlist from end to end: known commands, known options,
 * literal destinations, plain output files. Whatever it does not know is a
 * reason to ask, so a new curl option or an unusual piece of shell syntax
 * costs a prompt and never opens a hole.
 *
 * What the command line does not show is read from the box on every call: the
 * program each name runs (PATH), proxy variables, the tools' own configuration
 * (curlrc, wgetrc, ssh_config) and /etc/hosts. A file planted by an earlier
 * step, by whatever means, is seen by the next call. Hostnames are compared by
 * name and never looked up: whoever answers DNS for a trusted name decides
 * where it goes, which is why the settings page prefers addresses.
 */
declare(strict_types=1);

const CCU_TRUSTED_NET_MAX = 50;

/**
 * Filters that may share a command line with a trusted call, and a pattern
 * for the arguments they may not have. None of them runs a program or writes
 * a file without one of those arguments.
 */
const CCU_NET_COMPANIONS = [
    'cat' => null, 'cut' => null, 'echo' => null, 'egrep' => null, 'fgrep' => null, 'grep' => null,
    'head' => null, 'jq' => null, 'sleep' => null, 'tail' => null, 'tr' => null, 'true' => null, 'wc' => null,
    'printf' => '/^-/',                     // -v sets a variable
    'sort' => '/^(?:--(?:o|co)|-[^-]*o)/',  // -o/--output writes a file, --compress-program runs one
    'uniq' => '/^[^-]/',                    // "uniq IN OUT" writes OUT
];

/** Long options by command. "out" names a file that is written. */
const CCU_CURL_LONG = [
    'flag' => ['silent', 'show-error', 'fail', 'fail-with-body', 'verbose', 'include', 'show-headers', 'head', 'insecure',
        'ipv4', 'ipv6', 'globoff', 'get', 'no-buffer', 'remote-time', 'compressed', 'progress-bar',
        'no-progress-meter', 'retry-connrefused', 'retry-all-errors', 'http1.0', 'http1.1', 'http2', 'tlsv1.2', 'tlsv1.3',
        'basic', 'digest', 'create-dirs', 'path-as-is'],
    'value' => ['data', 'data-ascii', 'data-binary', 'data-raw', 'data-urlencode', 'json', 'form', 'form-string', 'header',
        'request', 'max-time', 'connect-timeout', 'retry', 'retry-delay', 'retry-max-time', 'user', 'user-agent',
        'oauth2-bearer', 'cookie', 'referer', 'range', 'upload-file', 'cacert', 'limit-rate', 'max-filesize'],
    'out' => ['output', 'cookie-jar', 'dump-header'],
];
const CCU_WGET_LONG = [
    'flag' => ['quiet', 'verbose', 'no-verbose', 'no-check-certificate', 'server-response', 'content-on-error',
        'continue', 'no-clobber', 'no-cache', 'inet4-only', 'inet6-only'],
    'value' => ['timeout', 'connect-timeout', 'read-timeout', 'tries', 'header', 'user-agent', 'method', 'post-data',
        'post-file', 'body-data', 'body-file', 'user', 'password'],
];

/** ssh -o keys that cannot change where the connection goes or run anything here. */
const CCU_SSH_O_KEYS = ['batchmode', 'connecttimeout', 'connectionattempts', 'stricthostkeychecking', 'userknownhostsfile',
    'globalknownhostsfile', 'loglevel', 'identitiesonly', 'passwordauthentication', 'preferredauthentications',
    'numberofpasswordprompts', 'serveraliveinterval', 'serveralivecountmax'];

/**
 * ssh_config keywords that cannot change where a connection goes, run or load
 * anything here, or open a forward. HostName, ProxyCommand, ProxyJump,
 * RemoteCommand, PermitLocalCommand, CanonicalizeHostname, UserKnownHostsFile
 * and Include are read on their own; every other keyword is a reason to ask.
 */
const CCU_SSH_CONFIG_OK = ['host', 'addkeystoagent', 'addressfamily', 'batchmode', 'casignaturealgorithms', 'certificatefile',
    'challengeresponseauthentication', 'checkhostip', 'ciphers', 'clearallforwardings', 'compression', 'connectionattempts',
    'connecttimeout', 'escapechar', 'fingerprinthash', 'forwardagent', 'forwardx11', 'forwardx11trusted',
    'globalknownhostsfile', 'gssapiauthentication', 'gssapidelegatecredentials', 'hashknownhosts',
    'hostbasedacceptedalgorithms', 'hostbasedauthentication', 'hostkeyalgorithms', 'identitiesonly', 'identityfile',
    'ipqos', 'kbdinteractiveauthentication', 'kexalgorithms', 'loglevel', 'logverbose', 'macs', 'numberofpasswordprompts',
    'passwordauthentication', 'port', 'preferredauthentications', 'pubkeyacceptedalgorithms', 'pubkeyacceptedkeytypes',
    'pubkeyauthentication', 'rekeylimit', 'requesttty', 'requiredrsasize', 'sendenv', 'serveralivecountmax',
    'serveraliveinterval', 'setenv', 'stricthostkeychecking', 'syslogfacility', 'tcpkeepalive', 'updatehostkeys', 'user',
    'verifyhostkeydns', 'visualhostkey'];

/** wgetrc commands (lower case, without "_" and "-") that cannot send wget elsewhere or write a file. */
const CCU_WGETRC_OK = ['cacertificate', 'cadirectory', 'checkcertificate', 'connecttimeout', 'dnstimeout', 'dotstyle',
    'hsts', 'httpkeepalive', 'inet4only', 'inet6only', 'iri', 'localencoding', 'passiveftp', 'preferfamily', 'progress',
    'quiet', 'readtimeout', 'remoteencoding', 'retryconnrefused', 'robots', 'serverresponse', 'timeout', 'tries',
    'useragent', 'verbose', 'wait', 'waitretry'];

/** Where the programs a trusted command may run live; a copy anywhere else could be anything. */
const CCU_SYSTEM_BIN = ['/usr/bin', '/bin', '/usr/sbin', '/sbin'];

// ---------------------------------------------------------------------------
// The list
// ---------------------------------------------------------------------------

/**
 * Split a TRUSTED_NET value (commas or spaces) into usable and unusable entries.
 * An entry is an IP address, a CIDR range or an exact hostname. Ranges wider
 * than the largest private block (/8, or /7 for IPv6) are refused: 0.0.0.0/0
 * would switch the rule off rather than narrow it.
 *
 * @return array{valid: list<string>, invalid: list<string>}
 */
function ccu_trusted_net_parse(string $raw): array
{
    $valid = [];
    $invalid = [];
    foreach (preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
        $norm = ccu_trusted_net_entry($entry);
        if ($norm === null || count($valid) >= CCU_TRUSTED_NET_MAX) {
            // Shown in logs and messages, so reduced to harmless characters.
            $invalid[] = substr(preg_replace('/[^A-Za-z0-9.:*\/_-]/', '?', $entry) ?? '?', 0, 64);
        } elseif (!in_array($norm, $valid, true)) {
            $valid[] = $norm;
        }
    }
    return ['valid' => $valid, 'invalid' => $invalid];
}

/** One entry in canonical form, or null. Only [a-z0-9.:/-] can come out of here. */
function ccu_trusted_net_entry(string $entry): ?string
{
    $entry = strtolower($entry);
    [$addr, $bits] = array_pad(explode('/', $entry, 2), 2, null);
    if (filter_var($addr, FILTER_VALIDATE_IP) !== false) {
        $bin = (string) inet_pton($addr);
        $text = (string) inet_ntop($bin);
        if ($bits === null) {
            return $text;
        }
        $v4 = strlen($bin) === 4;
        if (!preg_match('/^[0-9]{1,3}$/D', $bits) || (int) $bits < ($v4 ? 8 : 7) || (int) $bits > ($v4 ? 32 : 128)) {
            return null;
        }
        return $text . '/' . (int) $bits;
    }
    $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
    if (strlen($entry) > 253 || !preg_match("/^(?:$label\\.)*$label\$/D", $entry)) {
        return null;
    }
    // "10.1" and "0x7f000001" are spellings of an address, not names.
    return preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]*)$/D', $entry) ? null : $entry;
}

/** @param list<string> $trusted canonical entries */
function ccu_trusted_net_match(string $host, array $trusted): bool
{
    $host = strtolower($host);
    if (filter_var($host, FILTER_VALIDATE_IP) === false) {
        return in_array($host, $trusted, true);
    }
    $bin = (string) inet_pton($host);
    foreach ($trusted as $entry) {
        [$addr, $bits] = array_pad(explode('/', $entry, 2), 2, null);
        if (filter_var($addr, FILTER_VALIDATE_IP) === false) {
            continue;
        }
        $net = (string) inet_pton($addr);
        if (strlen($net) !== strlen($bin)) {
            continue;
        }
        $bits = $bits === null ? strlen($net) * 8 : (int) $bits;
        $bytes = intdiv($bits, 8);
        $mask = (0xff00 >> ($bits % 8)) & 0xff;
        if (substr($net, 0, $bytes) === substr($bin, 0, $bytes)
            && ($mask === 0 || (ord($net[$bytes]) & $mask) === (ord($bin[$bytes]) & $mask))) {
            return true;
        }
    }
    return false;
}

// ---------------------------------------------------------------------------
// Where the command runs
// ---------------------------------------------------------------------------

/**
 * What the verdict needs to know about the box. "root" prefixes every file it
 * reads; it is empty on a real server and only tests set it.
 *
 * @return array{addresses: ?list<string>, name: string, cwd: ?string, env: array<string, string>, root: string}
 */
function ccu_net_context(array $hookInput): array
{
    $cwd = $hookInput['cwd'] ?? null;
    return [
        'addresses' => ccu_own_addresses(),
        'name' => (string) gethostname(),
        'cwd' => is_string($cwd) && str_starts_with($cwd, '/') ? $cwd : null,
        'env' => getenv(),
        'root' => '',
    ];
}

/** Every address of this machine, or null when they cannot be listed. @return ?list<string> */
function ccu_own_addresses(): ?array
{
    $interfaces = function_exists('net_get_interfaces') ? @net_get_interfaces() : false;
    if (!is_array($interfaces)) {
        return null;
    }
    $out = [];
    foreach ($interfaces as $interface) {
        foreach ($interface['unicast'] ?? [] as $unicast) {
            if (isset($unicast['address'])) {
                $out[] = explode('%', (string) $unicast['address'])[0];
            }
        }
    }
    return $out === [] ? null : $out;
}

/**
 * Does this host name the server the session runs on? A login to it lands
 * outside the session's mount namespace, where the flash drive is writable.
 * True when it cannot be ruled out. An alias in DNS is not seen.
 *
 * @param ?list<string> $ownAddresses
 */
function ccu_is_this_server(string $host, ?array $ownAddresses, string $ownName): bool
{
    if ($ownAddresses === null) {
        return true;
    }
    $host = strtolower($host);
    if (filter_var($host, FILTER_VALIDATE_IP) === false) {
        $short = explode('.', $host)[0];
        return $short === 'localhost' || str_ends_with($host, '.localhost') || $short === explode('.', strtolower($ownName))[0];
    }
    $bin = (string) inet_pton($host);
    $special = strlen($bin) === 4
        ? in_array(ord($bin[0]), [0, 127], true)
        : str_starts_with($bin, str_repeat("\0", 10)); // ::, ::1 and IPv4-mapped addresses
    if ($special) {
        return true;
    }
    foreach ($ownAddresses as $own) {
        if (filter_var($own, FILTER_VALIDATE_IP) !== false && inet_pton($own) === $bin) {
            return true;
        }
    }
    return false;
}

/** The home directories the tools may read their files from. @return list<string> */
function ccu_net_homes(array $context): array
{
    $homes = [];
    $home = $context['env']['HOME'] ?? '';
    if (is_string($home) && str_starts_with($home, '/')) {
        $homes[] = rtrim($home, '/');
    }
    // curl and ssh fall back to (or only use) the account's home from passwd.
    $uid = function_exists('posix_geteuid') ? posix_geteuid() : 0;
    $pw = function_exists('posix_getpwuid') ? @posix_getpwuid($uid) : false;
    if (is_array($pw) && is_string($pw['dir'] ?? null) && str_starts_with($pw['dir'], '/')) {
        $homes[] = rtrim($pw['dir'], '/');
    }
    if ($uid === 0) {
        $homes[] = '/root';
    }
    return array_values(array_unique(array_map(static fn (string $h): string => $h === '' ? '/' : $h, $homes)));
}

/** A path as it is on the box (symlinks resolved, test root removed), or null. */
function ccu_net_realpath(string $path, string $root): ?string
{
    $real = realpath($root . $path);
    if ($real === false) {
        return null;
    }
    if ($root === '') {
        return $real;
    }
    $base = realpath($root);
    return $base !== false && str_starts_with($real . '/', $base . '/') ? (substr($real, strlen($base)) ?: '/') : null;
}

function ccu_net_exists(string $path, string $root): bool
{
    return file_exists($root . $path) || is_link($root . $path);
}

// ---------------------------------------------------------------------------
// Reading the shell command
// ---------------------------------------------------------------------------

/**
 * Split a bash command into simple commands, or null when it uses anything
 * beyond words, quotes, plain redirections and ; & && || | between commands.
 * Substitutions, groups, braces, here-documents and unquoted variables (which
 * can split into extra options) all give null.
 *
 * A word is ['text' => string, 'var' => ?int, 'glob' => ?int]: the text with
 * quotes resolved and the offset of its first "$NAME" and first unquoted glob
 * character, because nothing from there on is known for sure.
 *
 * @return ?list<array{words: list<array>, redirections: list<array>}>
 */
function ccu_shell_commands(string $cmd): ?array
{
    if (preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $cmd)) {
        return null;
    }
    $commands = [];
    $current = ['words' => [], 'redirections' => []];
    $word = null;
    $redirect = null; // 'in' or 'out' while its file name is still to come

    $endWord = static function () use (&$current, &$word, &$redirect): void {
        if ($word !== null) {
            unset($word['quoted']);
            if ($redirect === null) {
                $current['words'][] = $word;
            } else {
                $current['redirections'][] = $word + ['mode' => $redirect];
                $redirect = null;
            }
            $word = null;
        }
    };
    $endCommand = static function () use (&$commands, &$current, &$redirect, $endWord): bool {
        $endWord();
        if ($redirect !== null) {
            return false;
        }
        if ($current['words'] !== [] || $current['redirections'] !== []) {
            $commands[] = $current;
            $current = ['words' => [], 'redirections' => []];
        }
        return true;
    };
    $add = static function (string $text, bool $quoted = false) use (&$word): void {
        $word ??= ['text' => '', 'var' => null, 'glob' => null, 'quoted' => false];
        $word['text'] .= $text;
        $word['quoted'] = $word['quoted'] || $quoted;
    };
    $mark = static function (string $what) use (&$word, $add): void {
        $add('');
        $word[$what] ??= strlen($word['text']);
    };

    $len = strlen($cmd);
    for ($i = 0; $i < $len; $i++) {
        $c = $cmd[$i];
        $next = $cmd[$i + 1] ?? '';
        switch ($c) {
            case ' ':
            case "\t":
                $endWord();
                break;
            case '\\':
                if ($next === '') {
                    return null;
                }
                if ($next !== "\n") {
                    $add($next, true);
                }
                $i++;
                break;
            case "'":
                $end = strpos($cmd, "'", $i + 1);
                if ($end === false) {
                    return null;
                }
                $add(substr($cmd, $i + 1, $end - $i - 1), true);
                $i = $end;
                break;
            case '"':
                $add('', true);
                for ($i++; $i < $len && $cmd[$i] !== '"'; $i++) {
                    if ($cmd[$i] === '`') {
                        return null;
                    }
                    if ($cmd[$i] === '\\' && str_contains("\$`\"\\\n", $cmd[$i + 1] ?? ' ')) {
                        $i++;
                        $add($cmd[$i] === "\n" ? '' : $cmd[$i], true);
                    } elseif ($cmd[$i] === '$' && preg_match('/\G\$(?:[A-Za-z_][A-Za-z0-9_]*|\{[A-Za-z_][A-Za-z0-9_]*\}|\?)/', $cmd, $m, 0, $i)) {
                        $mark('var');
                        $add($m[0], true);
                        $i += strlen($m[0]) - 1;
                    } elseif ($cmd[$i] === '$' && preg_match('/\G\$[^\s"\/.,:;%\'=)\]}|]/', $cmd, $m, 0, $i)) {
                        return null; // $( ${x:-y} $1 $@ and the rest
                    } else {
                        $add($cmd[$i], true);
                    }
                }
                if ($i >= $len) {
                    return null;
                }
                break;
            case '$':
                if ($next !== '?') {
                    return null;
                }
                $mark('var');
                $add('$?');
                $i++;
                break;
            case '`':
            case '(':
            case ')':
            case '{':
            case '}':
                return null;
            case '*':
            case '?':
            case '[':
                $mark('glob');
                $add($c);
                break;
            case '#':
                if ($word !== null) {
                    $add($c);
                    break;
                }
                $i += strcspn($cmd, "\n", $i) - 1; // a comment; the newline is read next
                break;
            case "\n":
            case ';':
                if ($c === ';' && $next === ';') {
                    return null;
                }
                if (!$endCommand()) {
                    return null;
                }
                break;
            case '&':
            case '|':
                if ($next === $c) {
                    $i++;
                } elseif ($next === '>' || $next === '&') {
                    return null; // &> and |&
                }
                if (!$endCommand()) {
                    return null;
                }
                break;
            case '<':
            case '>':
                if ($word !== null && !$word['quoted'] && preg_match('/^[0-9]+$/D', $word['text'])) {
                    $word = null; // a file descriptor: 2>
                }
                $endWord();
                if ($redirect !== null) {
                    return null;
                }
                if (preg_match('/\G[<>]&(?:[0-9]+|-)(?=[\s;&|]|$)/', $cmd, $m, 0, $i)) {
                    $i += strlen($m[0]) - 1; // 2>&1
                    break;
                }
                if ($c === '>' && $next === '>') {
                    $i++;
                } elseif ($next !== '' && str_contains('<>&(|', $next)) {
                    return null;
                }
                $redirect = $c === '<' ? 'in' : 'out';
                break;
            default:
                $add($c);
        }
    }
    return $endCommand() ? $commands : null;
}

/** @param array $word */
function ccu_word_is_literal(array $word): bool
{
    return $word['var'] === null && $word['glob'] === null;
}

/** The part of a word before its first variable or glob character. */
function ccu_word_literal_length(array $word): int
{
    return min($word['var'] ?? PHP_INT_MAX, $word['glob'] ?? PHP_INT_MAX, strlen($word['text']));
}

/** A word made up here, such as a file name taken from a URL. */
function ccu_literal_word(string $text): array
{
    return ['text' => $text, 'var' => null, 'glob' => null];
}

/**
 * May a trusted call write here? Plain data files under /tmp or /mnt only:
 * nothing to expand, no hidden file or directory on the way, no symlink to
 * somewhere else and no second name for another file. A relative path counts
 * from the session's working directory and meets the same test. So the line
 * that calls out can never also write ~/.curlrc, ~/.ssh/config, /etc/wgetrc
 * or /etc/hosts for the next call to read.
 */
function ccu_is_plain_output(array $word, array $context): bool
{
    $path = $word['text'];
    if (!ccu_word_is_literal($word)) {
        return false;
    }
    if (in_array($path, ['-', '/dev/null', '/dev/stdout', '/dev/stderr'], true)) {
        return true;
    }
    if (!preg_match('#^[A-Za-z0-9_./+,=@-]+$#D', $path) || $path[0] === '-') {
        return false;
    }
    if ($path[0] !== '/') {
        if ($context['cwd'] === null) {
            return false;
        }
        $path = $context['cwd'] . '/' . $path;
    }
    $path = preg_replace('#/+#', '/', $path) ?? '';
    $path = preg_replace('#/\.(?=/|$)#', '', $path) ?? ''; // "./x" and "dir/." name the same place
    if (!preg_match('#^/(?:tmp|mnt)/[^/]#', $path) || str_contains($path, '/.')) {
        return false;
    }
    // The deepest part that exists already must be itself, with a single name.
    $probe = rtrim($path, '/');
    while (!ccu_net_exists($probe, $context['root'])) {
        $probe = dirname($probe);
    }
    if (ccu_net_realpath($probe, $context['root']) !== $probe) {
        return false;
    }
    $stat = is_file($context['root'] . $probe) ? @stat($context['root'] . $probe) : false;
    return !is_array($stat) || $stat['nlink'] <= 1;
}

// ---------------------------------------------------------------------------
// The verdict
// ---------------------------------------------------------------------------

/**
 * Why the guard must still ask about this command, or null when every part of
 * it is understood and nothing can send it outside the list. The reason is
 * shown in the prompt: it names options, hosts, files and variables, never a
 * value that might hold a secret.
 *
 * @param list<string> $trusted canonical entries
 * @param callable(string): bool $reachesNetwork the guard's own network rule
 * @param array $context ccu_net_context()
 */
function ccu_net_untrusted(string $cmd, array $trusted, callable $reachesNetwork, array $context): ?string
{
    $commands = ccu_shell_commands($cmd);
    if ($commands === null) {
        return 'the command uses shell syntax that is not checked';
    }
    foreach ($commands as ['words' => $words, 'redirections' => $redirections]) {
        foreach ($redirections as $r) {
            $ok = $r['mode'] === 'out'
                ? ccu_is_plain_output($r, $context)
                : ccu_word_is_literal($r) && ($r['text'] === '/dev/null' || !preg_match('#^/+dev/#', $r['text']));
            if (!$ok) {
                return 'a redirection to or from a place that is not checked';
            }
        }
        if ($words === []) {
            continue;
        }
        $name = ccu_word_is_literal($words[0]) ? $words[0]['text'] : '';
        $base = preg_match('#^(?:/[a-z]+)*/([a-z0-9]+)$#D', $name, $m) ? $m[1] : $name;
        $args = array_slice($words, 1);
        if (!array_key_exists($base, CCU_NET_COMPANIONS) && !in_array($base, ['curl', 'wget', 'ssh', 'scp'], true)) {
            return preg_match('/^[A-Za-z0-9_-]{1,32}$/D', $name)
                ? "$name is not a command that can be checked"
                : 'part of the command cannot be checked';
        }
        $problem = ccu_net_program_problem($name, $base, $context);
        if ($problem !== null) {
            return $problem;
        }
        if (array_key_exists($base, CCU_NET_COMPANIONS)) {
            foreach ($args as $arg) {
                if (CCU_NET_COMPANIONS[$base] !== null && preg_match(CCU_NET_COMPANIONS[$base], $arg['text'])) {
                    return "$base with an argument that is not checked";
                }
            }
            continue;
        }
        $call = match ($base) {
            'curl' => ccu_curl_call($args),
            'wget' => ccu_wget_call($args),
            'ssh' => ccu_ssh_call($args, $reachesNetwork),
            default => ccu_scp_call($args),
        };
        if (is_string($call)) {
            return $call;
        }
        if ($call['hosts'] === []) {
            return "$base without a destination";
        }
        foreach ($call['hosts'] as $host) {
            if (!ccu_trusted_net_match($host, $trusted)) {
                return "$host is not on the list";
            }
            if (($base === 'ssh' || $base === 'scp') && ccu_is_this_server($host, $context['addresses'], $context['name'])) {
                return "$base to this server itself leaves the session's read-only flash drive";
            }
            $problem = ccu_hosts_file_problem($host, $trusted, $context);
            if ($problem !== null) {
                return $problem;
            }
        }
        foreach ($call['writes'] as [$label, $word]) {
            if (!ccu_is_plain_output($word, $context)) {
                return "$label writes a file that is not plainly under /tmp or /mnt";
            }
        }
        $problem = ccu_net_setup_problem($base, $call, $trusted, $context);
        if ($problem !== null) {
            return $problem;
        }
    }
    // Every part was read; a command with no call at all (grep curl notes.txt)
    // only mentions a network tool.
    return null;
}

/**
 * Does the name run the system's program? A copy found earlier in PATH (in
 * /usr/local/bin, say, which is RAM and writable), or a relative PATH entry,
 * could do anything with a trusted destination.
 */
function ccu_net_program_problem(string $name, string $base, array $context): ?string
{
    $root = $context['root'];
    $found = null;
    if (str_contains($name, '/')) {
        $found = ccu_net_exists($name, $root) ? $name : null;
    } else {
        foreach (explode(':', (string) ($context['env']['PATH'] ?? '')) as $dir) {
            if (!str_starts_with($dir, '/')) {
                return "PATH has an entry that is not absolute, so $base could run a file from the working directory";
            }
            $file = rtrim($dir, '/') . "/$name";
            if (is_file($root . $file) && is_executable($root . $file)) {
                $found = $file;
                break;
            }
        }
    }
    if ($found === null) {
        return null; // nothing runs; the command fails
    }
    $real = ccu_net_realpath($found, $root);
    return $real !== null && in_array(dirname($real), CCU_SYSTEM_BIN, true)
        ? null
        : "$base runs $found, which is not the system's $base";
}

/**
 * Configuration the command line does not show: proxy variables, the tools'
 * own files, and HostName lines in ssh_config. -q (curl, first option),
 * --no-config (wget) and -F none (ssh, scp) skip the files; --noproxy '*'
 * (curl) and --no-proxy (wget) skip the proxy variables.
 */
function ccu_net_setup_problem(string $tool, array $call, array $trusted, array $context): ?string
{
    if (($tool === 'curl' || $tool === 'wget') && !$call['no_proxy']) {
        foreach ($context['env'] as $key => $value) {
            if (preg_match('/^(?:https?|all)_proxy$/iD', (string) $key) && trim((string) $value) !== '') {
                $skip = $tool === 'curl' ? "--noproxy '*'" : '--no-proxy';
                return "$tool would use the proxy in \$$key; $skip goes direct";
            }
        }
    }
    if ($call['no_config']) {
        return null;
    }
    return match ($tool) {
        'curl' => ccu_curlrc_problem($context),
        'wget' => ccu_wgetrc_problem($context),
        default => ccu_ssh_config_problem($trusted, $context),
    };
}

function ccu_curlrc_problem(array $context): ?string
{
    $skip = 'curl -q as the first option skips it';
    foreach (['CURL_HOME', 'XDG_CONFIG_HOME'] as $var) {
        if (trim((string) ($context['env'][$var] ?? '')) !== '') {
            return "\$$var is set, so curl may read a config file from there; $skip";
        }
    }
    // Every place curl 7.88 to 8.x looks, and both of the names it uses.
    foreach (ccu_net_homes($context) as $home) {
        foreach (['', '/.config'] as $sub) {
            foreach (['.curlrc', 'curlrc'] as $file) {
                $path = preg_replace('#/+#', '/', "$home$sub/$file") ?? '';
                if (ccu_net_exists($path, $context['root'])) {
                    return "curl reads $path; $skip";
                }
            }
        }
    }
    return null;
}

function ccu_wgetrc_problem(array $context): ?string
{
    $skip = 'wget --no-config skips it';
    foreach (['WGETRC', 'SYSTEM_WGETRC'] as $var) {
        if (trim((string) ($context['env'][$var] ?? '')) !== '') {
            return "\$$var is set, so wget reads a config file from there; $skip";
        }
    }
    $files = ['/etc/wgetrc', '/usr/local/etc/wgetrc'];
    foreach (ccu_net_homes($context) as $home) {
        $files[] = preg_replace('#/+#', '/', "$home/.wgetrc") ?? '';
    }
    foreach ($files as $file) {
        if (!ccu_net_exists($file, $context['root'])) {
            continue;
        }
        $lines = is_file($context['root'] . $file) ? @file($context['root'] . $file, FILE_IGNORE_NEW_LINES) : false;
        if ($lines === false) {
            return "wget reads $file, which the guard cannot read; $skip";
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $key = strtolower(str_replace(['_', '-'], '', trim(explode('=', $line, 2)[0])));
            if (!str_contains($line, '=') || !in_array($key, CCU_WGETRC_OK, true)) {
                return "wget reads $file, which has a setting the guard does not check; $skip";
            }
        }
    }
    return null;
}

function ccu_ssh_config_problem(array $trusted, array $context): ?string
{
    $files = [['/etc/ssh/ssh_config', '/etc/ssh']];
    foreach (ccu_net_homes($context) as $home) {
        $dir = preg_replace('#/+#', '/', "$home/.ssh") ?? '';
        $files[] = ["$dir/config", $dir];
    }
    foreach ($files as [$file, $base]) {
        $problem = ccu_ssh_config_file($file, $base, $trusted, $context, 0);
        if ($problem !== null) {
            return $problem;
        }
    }
    return null;
}

/** One ssh_config file and what it includes. $base resolves relative Include paths. */
function ccu_ssh_config_file(string $file, string $base, array $trusted, array $context, int $depth): ?string
{
    $root = $context['root'];
    if (!ccu_net_exists($file, $root)) {
        return null;
    }
    $skip = 'ssh -F none skips the configuration files';
    $lines = is_file($root . $file) && $depth < 8 ? @file($root . $file, FILE_IGNORE_NEW_LINES) : false;
    if ($lines === false) {
        return "ssh reads $file, which the guard cannot read; $skip";
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        if (!preg_match('/^([A-Za-z0-9]+)(?:\s*=\s*|\s+)(.*)$/D', $line, $m)) {
            return "ssh reads $file, which has a line the guard does not understand; $skip";
        }
        $key = strtolower($m[1]);
        $value = trim($m[2]);
        $one = strtolower(trim($value, '"'));
        if (in_array($key, CCU_SSH_CONFIG_OK, true)
            || (in_array($key, ['proxycommand', 'proxyjump', 'remotecommand'], true) && $one === 'none')
            || (in_array($key, ['permitlocalcommand', 'canonicalizehostname'], true) && $one === 'no')
            || ($key === 'userknownhostsfile' && preg_match('#^(?:/dev/null|~/\.ssh/known_hosts2?)(?:\s+~/\.ssh/known_hosts2?)*$#D', $one))) {
            continue;
        }
        if ($key === 'hostname') {
            if (!preg_match('/^[a-z0-9._:-]+$/D', $one) || !ccu_trusted_net_match($one, $trusted)) {
                return "ssh reads $file, which sends a host to a HostName that is not on the list; $skip";
            }
            if (ccu_is_this_server($one, $context['addresses'], $context['name'])) {
                return "ssh reads $file, which sends a host to this server itself; $skip";
            }
            $problem = ccu_hosts_file_problem($one, $trusted, $context);
            if ($problem !== null) {
                return $problem;
            }
            continue;
        }
        if ($key === 'include') {
            foreach (preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $pattern) {
                $pattern = trim($pattern, '"');
                if (!preg_match('#^[A-Za-z0-9_./*?~-]+$#D', $pattern) || str_contains($pattern, '..')) {
                    return "ssh reads $file, which includes files the guard cannot follow; $skip";
                }
                $patterns = match (true) {
                    str_starts_with($pattern, '~/') => array_map(static fn (string $h): string => $h . substr($pattern, 1), ccu_net_homes($context)),
                    $pattern[0] === '/' => [$pattern],
                    default => ["$base/$pattern"],
                };
                foreach ($patterns as $absolute) {
                    foreach (glob($root . $absolute) ?: [] as $included) {
                        $problem = ccu_ssh_config_file(substr($included, strlen($root)), $base, $trusted, $context, $depth + 1);
                        if ($problem !== null) {
                            return $problem;
                        }
                    }
                }
            }
            continue;
        }
        $shown = preg_match('/^[a-z0-9]{1,40}$/D', $key) ? $m[1] : 'a keyword';
        return "ssh reads $file, which sets $shown; $skip";
    }
    return null;
}

/** /etc/hosts must not send a trusted name to an address that is not on the list. */
function ccu_hosts_file_problem(string $host, array $trusted, array $context): ?string
{
    if (filter_var($host, FILTER_VALIDATE_IP) !== false || !ccu_net_exists('/etc/hosts', $context['root'])) {
        return null;
    }
    $lines = @file($context['root'] . '/etc/hosts', FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        return 'the guard cannot read /etc/hosts';
    }
    $host = strtolower($host);
    foreach ($lines as $line) {
        $fields = preg_split('/\s+/', trim(explode('#', $line, 2)[0]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($fields) < 2 || !in_array($host, array_map('strtolower', array_slice($fields, 1)), true)) {
            continue;
        }
        if (!ccu_trusted_net_match($fields[0], $trusted)) {
            $address = filter_var($fields[0], FILTER_VALIDATE_IP) !== false ? $fields[0] : 'an address';
            return "/etc/hosts sends $host to $address, which is not on the list";
        }
    }
    return null;
}

// ---------------------------------------------------------------------------
// The commands
// ---------------------------------------------------------------------------

/** An option as it may appear in a prompt: "-x" or "--proxy", never its value. */
function ccu_option_label(string $command, string $option): string
{
    return preg_match('/^--?[A-Za-z0-9#.-]{1,40}$/D', $option) ? "$command $option" : "$command with an option";
}

/**
 * The options in one "-abc" word, as [letter, value word or null]. A value is
 * the rest of the word or, when nothing is left, the next word ($i moves on).
 * A string is the reason why it cannot be read.
 *
 * @param list<array> $words
 * @return list<array{string, ?array}>|string
 */
function ccu_short_options(string $command, array $words, int &$i, string $flags, string $valued): array|string
{
    $word = $words[$i];
    $literal = ccu_word_literal_length($word);
    $out = [];
    for ($at = 1; $at < strlen($word['text']); $at++) {
        $letter = $word['text'][$at];
        if ($at >= $literal || !str_contains($flags . $valued, $letter)) {
            return ccu_option_label($command, $at >= $literal ? '' : "-$letter");
        }
        if (str_contains($flags, $letter)) {
            $out[] = [$letter, null];
            continue;
        }
        if ($at + 1 < strlen($word['text'])) {
            if ($at + 1 >= $literal) {
                // -d"$X" with an empty X is a bare -d, which takes the next word.
                return ccu_option_label($command, "-$letter");
            }
            $shift = static fn (?int $offset): ?int => $offset === null ? null : $offset - $at - 1;
            $value = ['text' => substr($word['text'], $at + 1), 'var' => $shift($word['var']), 'glob' => $shift($word['glob'])];
        } else {
            $value = $words[++$i] ?? null;
        }
        if ($value === null || $value['glob'] !== null) {
            return ccu_option_label($command, "-$letter");
        }
        $out[] = [$letter, $value];
        break;
    }
    return $out;
}

/**
 * The literal host of an http(s) URL, or of host[:port][/path] without a
 * scheme, and the rest of the URL; null when unclear.
 *
 * @return ?array{string, string}
 */
function ccu_url_parts(array $word): ?array
{
    // No user@, no "#" or "?" right after the host, no glob or variable up to
    // the first "/": the places where two URL readers can disagree.
    if (!preg_match('~^(?:https?://)?(\[[0-9a-f:.]+\]|[a-z0-9._-]+)(?::[0-9]{1,5})?(?:/|$)~iD', $word['text'], $m)
        || strlen($m[0]) > ccu_word_literal_length($word)
        || preg_match('/\s/', $word['text'])) {
        return null;
    }
    $host = $m[1];
    if ($host[0] === '[') {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return null;
        }
    }
    return [$host, substr($word['text'], strlen(rtrim($m[0], '/')))];
}

/** The file name curl -O or wget would save a URL under, or null when it is not plain. */
function ccu_url_file_name(array $word): ?string
{
    $parts = ccu_url_parts($word);
    if ($parts === null || !ccu_word_is_literal($word) || preg_match('/[?#]/', $parts[1])) {
        return null;
    }
    $name = substr($parts[1], strrpos($parts[1], '/') === false ? 0 : strrpos($parts[1], '/') + 1);
    if ($name === '') {
        return 'index.html';
    }
    return preg_match('/^[A-Za-z0-9_][A-Za-z0-9._+,=@-]*$/D', $name) ? $name : null;
}

/** An empty call: no host yet, nothing written, configuration and proxies in use. */
function ccu_new_call(): array
{
    return ['hosts' => [], 'writes' => [], 'no_config' => false, 'no_proxy' => false];
}

/** @param list<array> $args @return array|string the call, or the reason to ask */
function ccu_curl_call(array $args): array|string
{
    $call = ccu_new_call();
    $urls = [];
    $remoteName = false;
    for ($i = 0; $i < count($args); $i++) {
        $text = $args[$i]['text'];
        $options = [];
        if ($i === 0 && ccu_word_is_literal($args[0]) && in_array($text, ['-q', '--disable'], true)) {
            $call['no_config'] = true; // only as the very first argument
            continue;
        }
        if (str_starts_with($text, '--')) {
            $long = substr($text, 2);
            if (!ccu_word_is_literal($args[$i])) {
                return 'curl with an option';
            }
            if ($long === 'remote-name') {
                $remoteName = true;
                continue;
            }
            if (in_array($long, CCU_CURL_LONG['flag'], true)) {
                continue;
            }
            $kind = match (true) {
                $long === 'url' => 'url',
                $long === 'write-out' => 'format',
                $long === 'noproxy' => 'noproxy',
                in_array($long, CCU_CURL_LONG['value'], true) => 'value',
                in_array($long, CCU_CURL_LONG['out'], true) => 'out',
                default => null,
            };
            $value = $kind === null ? null : ($args[++$i] ?? null);
            if ($value === null || ($value['glob'] !== null && $kind !== 'url')) {
                return ccu_option_label('curl', $text);
            }
            $options[] = [$text, $kind, $value];
        } elseif (strlen($text) > 1 && $text[0] === '-') {
            $short = ccu_short_options('curl', $args, $i, '046fgGiIkNOqRsSv#', 'AbcCdDeFHmorTuwXz');
            if (is_string($short)) {
                return $short;
            }
            foreach ($short as [$letter, $value]) {
                if ($letter === 'O') {
                    $remoteName = true;
                } elseif ($value !== null) {
                    $kind = match (true) {
                        $letter === 'w' => 'format',
                        str_contains('ocD', $letter) => 'out',
                        default => 'value',
                    };
                    $options[] = ["-$letter", $kind, $value];
                }
            }
        } else {
            $options[] = ['', 'url', $args[$i]];
        }
        foreach ($options as [$label, $kind, $value]) {
            if ($kind === 'url') {
                $parts = ccu_url_parts($value);
                if ($parts === null) {
                    return 'a curl destination that is not a plain http(s) URL';
                }
                $call['hosts'][] = $parts[0];
                $urls[] = $value;
            } elseif ($kind === 'out') {
                $call['writes'][] = [ccu_option_label('curl', $label), $value];
            } elseif ($kind === 'noproxy') {
                if (!ccu_word_is_literal($value)) {
                    return ccu_option_label('curl', $label);
                }
                $call['no_proxy'] = $call['no_proxy'] || $value['text'] === '*';
            } elseif ($kind === 'format' && (!ccu_word_is_literal($value) || preg_match('/^@|%output/i', $value['text']))) {
                // %output{file} in a -w format writes a file; @file hides the format.
                return ccu_option_label('curl', $label);
            }
        }
    }
    if ($remoteName) {
        foreach ($urls as $url) {
            $name = ccu_url_file_name($url);
            if ($name === null) {
                return 'curl -O with a URL whose file name is not plain';
            }
            $call['writes'][] = ['curl -O', ccu_literal_word($name)];
        }
    }
    return $call;
}

/** @param list<array> $args @return array|string the call, or the reason to ask */
function ccu_wget_call(array $args): array|string
{
    $call = ccu_new_call();
    $urls = [];
    $noRedirects = false;
    $named = false;
    $spider = false;
    for ($i = 0; $i < count($args); $i++) {
        $text = $args[$i]['text'];
        if (str_starts_with($text, '--')) {
            [$long, $glued] = array_pad(explode('=', substr($text, 2), 2), 2, null);
            if ($args[$i]['glob'] !== null || ($glued === null && $args[$i]['var'] !== null)) {
                return 'wget with an option';
            }
            if ($glued === null && in_array($long, ['no-config', 'no-proxy', 'spider'], true)) {
                $call['no_config'] = $call['no_config'] || $long === 'no-config';
                $call['no_proxy'] = $call['no_proxy'] || $long === 'no-proxy';
                $spider = $spider || $long === 'spider';
                continue;
            }
            if ($glued === null && in_array($long, CCU_WGET_LONG['flag'], true)) {
                continue;
            }
            if ($long !== 'output-document' && $long !== 'max-redirect' && !in_array($long, CCU_WGET_LONG['value'], true)) {
                return ccu_option_label('wget', "--$long");
            }
            $value = $glued === null
                ? ($args[++$i] ?? null)
                : ['text' => $glued, 'var' => $args[$i]['var'] === null ? null : max(0, $args[$i]['var'] - strlen($long) - 3), 'glob' => null];
            if ($value === null || $value['glob'] !== null) {
                return ccu_option_label('wget', "--$long");
            }
            if ($long === 'output-document') {
                $named = true;
                $call['writes'][] = ['wget --output-document', $value];
            } elseif ($long === 'max-redirect') {
                $noRedirects = ccu_word_is_literal($value) && $value['text'] === '0';
            }
        } elseif (strlen($text) > 1 && $text[0] === '-') {
            if (in_array($text, ['-nv', '-nc'], true)) {
                continue;
            }
            $short = ccu_short_options('wget', $args, $i, '46cqSv', 'OTtU');
            if (is_string($short)) {
                return $short;
            }
            foreach ($short as [$letter, $value]) {
                if ($letter === 'O') {
                    $named = true;
                    $call['writes'][] = ['wget -O', $value];
                }
            }
        } else {
            $parts = ccu_url_parts($args[$i]);
            if ($parts === null) {
                return 'a wget destination that is not a plain http(s) URL';
            }
            $call['hosts'][] = $parts[0];
            $urls[] = $args[$i];
        }
    }
    if (!$noRedirects && $call['hosts'] !== []) {
        return 'wget follows redirects to other hosts unless --max-redirect=0 is given';
    }
    if (!$named && !$spider) {
        // Without -O, wget saves each URL under its own file name, here.
        foreach ($urls as $url) {
            $name = ccu_url_file_name($url);
            if ($name === null) {
                return 'wget without -O, for a URL whose file name is not plain';
            }
            $call['writes'][] = ['wget', ccu_literal_word($name)];
        }
    }
    return $call;
}

/**
 * The options ssh and scp share, into $call. -F only as "-F none", which
 * skips every configuration file. Returns the reason to ask, or null.
 *
 * @param list<array{string, ?array}> $options
 */
function ccu_ssh_options(string $command, array $options, array &$call): ?string
{
    foreach ($options as [$letter, $value]) {
        if ($value === null) {
            continue;
        }
        $text = $value['text'];
        $ok = ccu_word_is_literal($value) && match ($letter) {
            'p', 'P' => preg_match('/^[0-9]{1,5}$/D', $text) === 1,
            'F' => $text === 'none',
            'o' => preg_match('/^([A-Za-z]+)(?:=|\s+)([A-Za-z0-9_.,\/-]+)$/D', $text, $m) === 1
                && in_array(strtolower($m[1]), CCU_SSH_O_KEYS, true),
            default => true, // -i file, -l user or limit
        };
        if (!$ok) {
            return ccu_option_label($command, "-$letter");
        }
        if ($letter === 'F') {
            $call['no_config'] = true;
        } elseif ($letter === 'o' && strtolower($m[1]) === 'userknownhostsfile') {
            $call['writes'][] = ["$command -o UserKnownHostsFile", ccu_literal_word($m[2])];
        }
    }
    return null;
}

/**
 * ssh reads options before and after the host; everything from the next word
 * on is the remote command, which must not reach further into the network.
 *
 * @param list<array> $args
 * @param callable(string): bool $reachesNetwork
 * @return array|string the call, or the reason to ask
 */
function ccu_ssh_call(array $args, callable $reachesNetwork): array|string
{
    $call = ccu_new_call();
    for ($i = 0; $i < count($args); $i++) {
        $text = $args[$i]['text'];
        if (str_starts_with($text, '-')) {
            $options = strlen($text) > 1 && $text !== '--'
                ? ccu_short_options('ssh', $args, $i, '46aCknqTtvx', 'Filop')
                : 'ssh with an option';
            $problem = is_string($options) ? $options : ccu_ssh_options('ssh', $options, $call);
            if ($problem !== null) {
                return $problem;
            }
            continue;
        }
        if ($call['hosts'] === []) {
            if (!ccu_word_is_literal($args[$i]) || !preg_match('/^(?:[A-Za-z0-9._-]+@)?([A-Za-z0-9._:-]+)$/D', $text, $m)) {
                return 'an ssh destination that is not a plain [user@]host';
            }
            $call['hosts'][] = $m[1];
            continue;
        }
        $remote = implode(' ', array_column(array_slice($args, $i), 'text'));
        if ($reachesNetwork($remote)) {
            return "a command on {$call['hosts'][0]} that reaches the network itself";
        }
        break;
    }
    return $call;
}

/** @param list<array> $args @return array|string the call, or the reason to ask */
function ccu_scp_call(array $args): array|string
{
    $call = ccu_new_call();
    $operands = [];
    for ($i = 0; $i < count($args); $i++) {
        $text = $args[$i]['text'];
        if (str_starts_with($text, '-')) {
            $options = $operands === [] && strlen($text) > 1 && $text !== '--'
                ? ccu_short_options('scp', $args, $i, '346BCOpqrv', 'FiloP')
                : 'scp with an option';
            $problem = is_string($options) ? $options : ccu_ssh_options('scp', $options, $call);
            if ($problem !== null) {
                return $problem;
            }
            continue;
        }
        $literal = substr($text, 0, ccu_word_literal_length($args[$i]));
        if (preg_match('#^(?:[A-Za-z0-9._-]+@)?(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9._-]+):#', $literal, $m) && !str_starts_with(substr($text, strlen($m[0])), '//')) {
            $call['hosts'][] = trim($m[1], '[]');
            $operands[] = null;
        } elseif (!preg_match('#^[^:]*/#', $literal) && (!ccu_word_is_literal($args[$i]) || $text === '' || str_contains($text, ':'))) {
            // A local path has a "/" before any ":". A bare glob such as *.txt
            // could match a file that is named like an option or a remote host.
            return 'an scp path that is not plain';
        } else {
            $operands[] = $args[$i];
        }
    }
    // The last operand is the destination; a local one is written.
    $last = end($operands);
    if (count($operands) >= 2 && is_array($last)) {
        $call['writes'][] = ['scp', $last];
    }
    return $call;
}
