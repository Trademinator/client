<?php
declare(strict_types=1);

namespace Trademinator\Client\M6;

use RuntimeException;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Console\Question\Question;

/** Local, user-owned terminal only. No credentials in argv, stdout or activity. */
final class AuthSetup
{
    public static function run(Auth $auth, array $options): array
    {
        $replace = ($options['replace'] ?? false) === true;
        $totp = ($options['totp'] ?? false) === true;
        $pipe = ($options['password-stdin'] ?? false) === true;
        if ($auth->configured() && !$replace) {
            throw new RuntimeException('Already configured. Use --replace to reset access and revoke all sessions.');
        }
        if ($pipe) {
            if ($totp || stream_isatty(STDIN)) { throw new RuntimeException('Use a pipe for --password-stdin and an interactive terminal for --totp.'); }
            $line = fgets(STDIN, 1027);
            if ($line === false) { throw new RuntimeException('No password supplied.'); }
            $password = rtrim($line, "\r\n");
        } else {
            if (!stream_isatty(STDIN) || !stream_isatty(STDERR)) {
                throw new RuntimeException('Use an interactive terminal or pipe one password with --password-stdin.');
            }
            if (!$totp && $auth->totpEnabled()) {
                fwrite(STDERR, "Replacing access without --totp removes the existing second factor.\n");
            }
            $password = self::hidden('New Web UI password (minimum 12 bytes) ');
            if (!hash_equals($password, self::hidden('Repeat the new password '))) {
                throw new RuntimeException('Passwords do not match. Settings unchanged.');
            }
        }
        $seed = null;
        $code = '';
        if ($totp) {
            Totp::requireSodium();
            $seed = Totp::generate();
            fwrite(STDERR, "Add this private key to your authenticator (SHA-1, six digits, 30 seconds).\n".$seed."\n");
            $code = self::hidden('Enter the current six-digit code ');
        }
        return $auth->provision($password, $replace, $seed, $code);
    }

    private static function hidden(string $prompt): string
    {
        $question = (new Question($prompt))->setHidden(true)->setHiddenFallback(false)->setTrimmable(false);
        $line = (new QuestionHelper())->ask(new ArrayInput([]), new StreamOutput(STDERR), $question);
        return rtrim((string) $line, "\r\n");
    }
}
