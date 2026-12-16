<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;

use RuntimeException;
use Trademinator\Client\M1\{Config, Control, Paths};

final class Cli
{
    public static function run(string $command, array $argv): array
    {
        $options = [];
        $flags = match ($command) {
            'web-setup' => ['replace','totp','password-stdin'],
            'instances' => ['lan'],
            default => [],
        };
        $values = match ($command) {
            'web-setup' => ['config','data-dir'],
            'languages' => ['config','data-dir','install','remove','sha256','template'],
            'instances' => ['manual','save','forget','label'],
            'ui' => ['config','data-dir','command','args'],
        };
        foreach ($argv as $arg) {
            if (!preg_match('/^--([a-z0-9-]+)(?:=(.+))?$/D', $arg, $parts) || isset($options[$parts[1]])
                || !in_array($parts[1], isset($parts[2]) ? $values : $flags, true)) {
                throw new RuntimeException('Unknown or duplicate option. See help.');
            }
            $options[$parts[1]] = $parts[2] ?? true;
        }
        umask(0077);
        if ($command === 'instances') { return Instances::discover($options); }
        $config = Config::load($options['config'] ?? null, $options['data-dir'] ?? null);
        if ($command === 'ui') {
            $args = json_decode($options['args'] ?? '{}', true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($args)) { throw new RuntimeException('Expected a JSON argument object.'); }
            $name = $options['command'] ?? 'commands';
            return Control::request($config, 'ui', compact('name','args'));
        }
        $paths = new Paths($config);
        $paths->ensure();
        $dir = Settings::directory($config->dataDir);
        if ($command === 'languages') { return (new Languages($dir))->manage($options); }
        return Auth::setup($dir, $options);
    }
}
