<?php

declare(strict_types=1);

namespace Lapis\Backup;

use Closure;
use Lapis\Forms\CaptchaKeys;
use Lapis\SiteCodeWasInvalid;
use Override;
use RuntimeException;

use function array_filter;
use function array_map;
use function array_search;
use function array_values;
use function basename;
use function explode;
use function fclose;
use function function_exists;
use function fwrite;
use function implode;
use function is_resource;
use function preg_match;
use function proc_close;
use function proc_open;
use function str_starts_with;
use function stream_get_contents;
use function trim;

/**
 * Backups copied to a server over SFTP, with the `sftp` command (OpenSSH) and a key:
 *
 *   backupOffsite: SftpTarget::fromEnv()    // BACKUP_SFTP_HOST, BACKUP_SFTP_USER, … in .env
 *
 * No password prompts (BatchMode): the key must work without one, and the
 * host must be in known_hosts (connect once with `sftp user@host` by hand).
 * The command runs without a shell, its arguments checked.
 */
// @mago-expect lint:cyclomatic-complexity the sftp calls with their error cases, and the option checks.
final readonly class SftpTarget implements OffsiteTarget
{
    /** Runs sftp: the command line and the batch on stdin give [exit code, output, or the errors on failure]. */
    private Closure $run;

    /**
     * Checks the options: a missing or malformed one is a mistake in lapis.config.php or .env (SiteCodeWasInvalid).
     *
     * @param string $path the folder on the server, relative to the home folder or absolute
     * @param ?string $key the private key file (else ssh's defaults)
     * @param ?Closure(list<string>, string): array{0: int, 1: string} $run a test gives a fake
     */
    // @mago-expect lint:excessive-parameter-list the target's options, named in lapis.config.php or read by fromEnv().
    public function __construct(
        public string $host,
        public string $user,
        public string $path = 'backups',
        public int $port = 22,
        public ?string $key = null,
        ?Closure $run = null,
    ) {
        // Each rule is one line: the message => whether the option passes. No leading "-": sftp would take it as an option.
        $rules = [
            "host '{$host}' is no host name (BACKUP_SFTP_HOST)" => 1 === preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]*$/', $host),
            "user '{$user}' is no user name (BACKUP_SFTP_USER)" => 1 === preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]*$/', $user),
            "path '{$path}': letters, digits and . _ / ~ - only (BACKUP_SFTP_PATH)" => 1 === preg_match('#^[A-Za-z0-9._/~-]+$#', $path),
            "port {$port} is no port (BACKUP_SFTP_PORT)" => $port >= 1 && $port <= 65_535,
            'the key file path has a quote, a backslash or a line break (BACKUP_SFTP_KEY)' => self::quotable($key ?? ''),
        ];
        $error = array_search(false, $rules, strict: true);

        if (false !== $error) {
            throw new SiteCodeWasInvalid("lapis.config.php backupOffsite (SftpTarget): {$error}.");
        }

        $this->run = $run ?? self::exec(...);
    }

    /** The target from .env, or null without BACKUP_SFTP_HOST (offsite backups off). */
    public static function fromEnv(): ?self
    {
        $host = CaptchaKeys::env('BACKUP_SFTP_HOST');

        return null === $host
            ? null
            : new self(
                host: $host,
                user: CaptchaKeys::env('BACKUP_SFTP_USER') ?? '',
                path: CaptchaKeys::env('BACKUP_SFTP_PATH') ?? 'backups',
                port: (int) (CaptchaKeys::env('BACKUP_SFTP_PORT') ?? 22),
                key: CaptchaKeys::env('BACKUP_SFTP_KEY'),
            );
    }

    /** sftp://user@host:port/path */
    #[Override]
    public function name(): string
    {
        return "sftp://{$this->user}@{$this->host}:{$this->port}/{$this->path}";
    }

    /**
     * Uploads under a temporary name, then renames: a broken upload never looks like a backup.
     *
     * @throws RuntimeException
     */
    #[Override]
    public function upload(string $file, string $name): void
    {
        $safe = self::quotable($file) && 1 !== preg_match('/[*?\[]/', $file);

        if (! $safe) {
            throw new RuntimeException("sftp cannot upload a file whose path has quotes, backslashes or wildcards: {$file}");
        }

        $remote = $this->remote($name);
        // "-" first: mkdir may fail when the folder is there.
        $this->batch("-mkdir \"{$this->path}\"", "put \"{$file}\" \"{$remote}.part\"", "rename \"{$remote}.part\" \"{$remote}\"");
    }

    /** @throws RuntimeException */
    #[Override]
    public function list(): array
    {
        $lines = explode("\n", $this->batch("ls -1 \"{$this->path}\""));
        // sftp echoes each batch command with its "sftp> " prompt.
        $names = array_map(
            static fn (string $line): string => basename(trim($line)),
            array_filter($lines, static fn (string $line): bool => '' !== trim($line) && ! str_starts_with($line, 'sftp>')),
        );

        return array_values($names);
    }

    /** @throws RuntimeException */
    #[Override]
    public function delete(string $name): void
    {
        $this->batch("rm \"{$this->remote($name)}\"");
    }

    /**
     * Runs sftp with these batch commands; any failing (without "-") stops it with an error.
     *
     * @throws RuntimeException
     */
    private function batch(string ...$commands): string
    {
        $command = ['sftp', '-b', '-', '-P', (string) $this->port, '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=10'];

        if (null !== $this->key) {
            $command = [...$command, '-i', $this->key];
        }

        /** @var array{0: int, 1: string} $result */
        $result = ($this->run)([...$command, "{$this->user}@{$this->host}"], implode("\n", $commands) . "\n");
        [$code, $output] = $result;

        if (0 !== $code) {
            throw new RuntimeException("sftp failed ({$code}): " . trim($output));
        }

        return $output;
    }

    /**
     * The remote path of a backup.
     *
     * @throws RuntimeException
     */
    private function remote(string $name): string
    {
        $valid = 1 === preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._-]*$/', $name);

        if (! $valid) {
            throw new RuntimeException("Not a backup name: {$name}");
        }

        return "{$this->path}/{$name}";
    }

    /**
     * Whether a path can go between double quotes in an sftp batch.
     *
     * @pure
     */
    private static function quotable(string $path): bool
    {
        return 1 !== preg_match('/["\\\\\r\n\0]/', $path);
    }

    /**
     * Runs the command (no shell), feeding $input on stdin: [exit code, stdout, or stderr on failure].
     *
     * @param list<string> $command
     *
     * @return array{0: int, 1: string}
     *
     * @throws RuntimeException
     */
    private static function exec(array $command, string $input): array
    {
        $available = function_exists('proc_open');

        if (! $available) {
            throw new RuntimeException('proc_open is disabled on this server: SFTP backups need it.');
        }

        $pipes = [];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (! is_resource($process)) {
            throw new RuntimeException('Cannot run sftp: is OpenSSH installed?');
        }

        // Widened via array<int, mixed>: Mago 1.62 and 1.66 disagree on proc_open's $pipes keys.
        /** @var array<int, mixed> $handles */
        $handles = $pipes;
        /** @var mixed $stdin */
        $stdin = $handles[0] ?? null;
        /** @var mixed $stdout */
        $stdout = $handles[1] ?? null;
        /** @var mixed $stderr */
        $stderr = $handles[2] ?? null;

        if (! is_resource($stdin) || ! is_resource($stdout) || ! is_resource($stderr)) {
            throw new RuntimeException('Cannot run sftp: is OpenSSH installed?');
        }
        fwrite($stdin, $input);
        fclose($stdin);
        // shortcut: stdout is read before stderr; fine for short batches, a pipe deadlock if sftp ever wrote >64 kB to stderr.
        $output = (string) stream_get_contents($stdout);
        $errors = (string) stream_get_contents($stderr);
        fclose($stdout);
        fclose($stderr);
        $code = proc_close($process);

        return [$code, 0 === $code || '' === trim($errors) ? $output : $errors];
    }
}
