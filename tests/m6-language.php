<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\Backup;
use Trademinator\Client\M6\Languages;

$checks = 0;
function langCheck(bool $ok, string $description): void
{
    global $checks;
    if (!$ok) { throw new RuntimeException('FAIL '.$description); }
    ++$checks;
    echo "PASS $description\n";
}

function langReject(callable $operation, string $name): void
{
    try { $operation(); } catch (RuntimeException) { langCheck(true, $name); return; }
    langCheck(false, $name);
}

$root = sys_get_temp_dir().'/tm-language-'.bin2hex(random_bytes(12));
Backup::ensureDirectory($root);
try {
    $service = new Languages($root);
    $file = $root.'/download.json';
    $install = static function (array $pack) use ($service, $file): array {
        file_put_contents($file, json_encode($pack, JSON_THROW_ON_ERROR));
        return $service->manage(['install' => $file, 'sha256' => hash_file('sha256', $file)]);
    };
    langCheck($service->available() === ['en'], 'only neutral English initially');
    $html = file_get_contents(dirname(__DIR__).'/m6/web/index.html');
    preg_match_all('/data-i18n="([^"]+)"/', $html, $keys);
    langCheck($keys[1] && !array_diff($keys[1], array_keys($service->catalog())), 'all Web UI labels have neutral English keys');
    langCheck($service->get('sign_in') === 'Sign in', 'bundled English');
    langCheck($service->get('missing.key') === 'missing.key', 'missing key fallback');
    langCheck($service->catalog('de-DE') === $service->catalog('en'), 'missing package fallback');
    langReject(fn() => $service->manage(['remove' => 'en']), 'cannot remove English');
    langReject(fn() => $install($service->manage(['template' => 'en'])), 'cannot overwrite English');
    $es = $service->manage(['template' => 'es']);
    langCheck($es['package'] === 'trademinator/client/es' && $es['messages'] === $service->catalog(), 'complete export');
    $es['messages'] = ['sign_in' => 'Iniciar sesión', 'market' => 'Mercado', 'activity_count' => 'Eventos: :count'];
    $result = $install($es);
    langCheck($result['languages']['es'] === '1.0.0' && $result['sha256'] === hash_file('sha256', $file), 'verified install and version');
    langCheck($service->get('activity_count', ['count' => 3], 'es') === 'Eventos: 3', 'named substitution');
    langCheck($service->get('market', [], 'es-ES') === 'Mercado', 'region inherits language');
    $mx = $service->manage(['template' => 'ES_mx']);
    $mx['messages'] = ['sign_in' => 'Entrar'];
    $install($mx);
    $catalog = $service->catalog('es-MX');
    langCheck($catalog['sign_in'] === 'Entrar' && $catalog['market'] === 'Mercado'
        && $catalog['sign_out'] === 'Sign out', 'regional, language and English cascade');
    langCheck((new Languages($root))->available() === ['en', 'es', 'es-MX'], 'installed languages persist');
    langCheck((new Languages($root.'/other'))->available() === ['en'], 'per-instance isolation');
    langReject(fn() => $service->manage(['install' => $file, 'sha256' => str_repeat('0', 64)]), 'checksum mismatch');
    langReject(fn() => $service->manage(['install' => 'https://invalid.example/es.json']), 'no remote reads');
    langReject(fn() => $service->manage(['install' => 'php://input']), 'no streams');
    langReject(fn() => $service->catalog('../etc'), 'catalog path traversal');
    langReject(fn() => $service->manage(['remove' => '../es']), 'remove path traversal');
    foreach ([
        'foreign namespace' => ['package' => 'other/es'],
        'package traversal' => ['package' => 'trademinator/client/../../es'],
        'unsupported format' => ['format' => 2],
        'invalid version' => ['version' => 'current'],
        'code' => ['script' => 'bad'],
        'markup' => ['messages' => ['sign_in' => '<script>']],
        'unknown key' => ['messages' => ['unknown.key' => 'oops']],
        'nested structures' => ['messages' => ['market' => ['nested']]],
        'missing placeholder' => ['messages' => ['activity_count' => 'Eventos']],
        'control characters' => ['messages' => ['market' => "\x1b[0m"]],
    ] as $name => $change) {
        langReject(fn() => $install(array_replace($es, $change)), 'reject '.$name);
    }
    file_put_contents($file, str_repeat('x', 262145));
    langReject(fn() => $service->manage(['install' => $file]), 'bounded input');
    langCheck($service->catalog('es-MX') === $catalog, 'failed updates leave working files intact');
    $es['version'] = '1.0.1';
    $es['messages']['market'] = 'Par';
    $install($es);
    langCheck($service->catalog('es-MX')['market'] === 'Par', 'updated catalog available without restart');
    file_put_contents($root.'/languages/messages-es-MX.json', '{');
    langCheck($service->available() === ['en', 'es'] && $service->catalog('es-MX') === $service->catalog('es'), 'corrupt package fallback');
    $service->manage(['remove' => 'es-MX']);
    $service->manage(['remove' => 'es']);
    langCheck($service->available() === ['en'] && $service->catalog('es-MX') === $service->catalog(), 'remove restores English');
} finally {
    Backup::removeTree($root);
}
echo "M6 languages: $checks checks passed.\n";
