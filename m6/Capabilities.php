<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;

/** Descriptive release inventory, never an authorization or dispatch table. */
final class Capabilities
{
    private const DIMENSIONS = ['actions', 'scopes', 'batches', 'fields', 'formats', 'guards'];
    private const STATES = ['implemented', 'planned', 'unavailable'];

    public static function catalogue(): array
    {
        $catalogue = json_decode(file_get_contents(__DIR__.'/capabilities.json'), true, 64, JSON_THROW_ON_ERROR);
        // Coverage is inherited only by implemented/planned interfaces. Unavailable
        // interfaces always start empty; explicit overrides remain auditable.
        $empty = array_fill_keys([...self::DIMENSIONS, 'format_fields'], []);
        foreach ($catalogue['capabilities'] as &$row) {
            foreach ($row['interfaces'] as &$view) {
                $view += $view['status'] === 'unavailable' ? $empty : $row['coverage'];
            }
            unset($view);
        }
        unset($row);
        return $catalogue;
    }

    /** Accept an explicit catalogue so negative fixtures exercise the production checker. */
    public static function violations(array $catalogue): array
    {
        $errors = [];
        if (($catalogue['schema_version'] ?? null) !== 1 || !is_array($catalogue['capabilities'] ?? null)) {
            return ['Invalid capability catalogue schema'];
        }
        $seen = [];
        $commands = [];
        foreach ($catalogue['capabilities'] as $row) {
            $id = $row['id'] ?? '';
            if (!is_string($id) || $id === '' || isset($seen[$id])) { $errors[] = 'Missing or duplicate capability ID'; }
            $seen[$id] = true;
            foreach (['kind','help','service','proof','disclosure'] as $key) {
                if (!is_string($row[$key] ?? null) || $row[$key] === '') { $errors[] = "$id: missing $key"; }
            }
            if (!is_array($row['evidence'] ?? null) || !$row['evidence']) { $errors[] = "$id: missing evidence"; }
            $command = $row['command'] ?? null;
            if ($command !== null) {
                if (isset($commands[$command])) { $errors[] = "$id: duplicate command mapping"; }
                $commands[$command] = $row;
            }
            $interfaces = $row['interfaces'] ?? [];
            foreach (['web','telegram','text','cli'] as $interface) {
                $view = $interfaces[$interface] ?? [];
                if (!in_array($view['status'] ?? null, self::STATES, true)) { $errors[] = "$id: invalid $interface status"; }
                if (!is_string($view['equivalent'] ?? null) || $view['equivalent'] === '') { $errors[] = "$id: missing $interface equivalent"; }
                foreach (self::DIMENSIONS as $dimension) {
                    $values = $view[$dimension] ?? null;
                    if (!is_array($values) || !array_is_list($values) || array_filter($values, static fn($v) => !is_string($v) || $v === '')
                        || count($values) !== count(array_unique($values))) { $errors[] = "$id: invalid $interface $dimension"; }
                }
                if (!is_array($view['format_fields'] ?? null) || array_diff($view['formats'] ?? [], array_keys($view['format_fields'] ?? []))) {
                    $errors[] = "$id: missing $interface format fields";
                }
                foreach ($view['format_fields'] ?? [] as $format => $fields) {
                    if (!in_array($format, $view['formats'] ?? [], true) || !is_array($fields) || !array_is_list($fields)
                        || array_filter($fields, static fn($v) => !is_string($v))
                        || (is_array($fields) && array_diff($fields, $view['fields'] ?? []))) {
                        $errors[] = "$id: invalid $interface format fields";
                    }
                }
                if (($view['status'] ?? null) === 'planned' && empty($view['milestone'])) { $errors[] = "$id: missing $interface milestone"; }
            }
            $web = $interfaces['web'] ?? [];
            $telegram = $interfaces['telegram'] ?? [];
            $text = $interfaces['text'] ?? [];
            if (($telegram['status'] ?? null) === 'implemented') {
                if (($web['status'] ?? null) !== 'implemented') { $errors[] = "$id: Telegram requires implemented WebUI"; }
                $errors = [...$errors, ...self::excess($id, 'Telegram', $telegram, $web)];
                if (empty($row['remote_evidence'])) { $errors[] = "$id: Telegram requires scoped authorization and parity evidence"; }
                if (($row['remote_allowed'] ?? false) !== true) { $errors[] = "$id: restricted capability cannot be exposed to Telegram"; }
            }
            if (in_array($web['status'] ?? null, ['implemented','planned'], true)) {
                if (!in_array($text['status'] ?? null, ['implemented','planned'], true)) { $errors[] = "$id: WebUI requires a Text UI mapping"; }
                $errors = [...$errors, ...self::excess($id, 'WebUI', $web, $text)];
                if (($text['status'] ?? null) === 'implemented' && empty($row['text_evidence'])) { $errors[] = "$id: implemented Text UI requires evidence"; }
            }
        }
        foreach (Registry::describe() as $command => $definition) {
            $row = $commands[$command] ?? null;
            if ($row === null) { $errors[] = "Unmapped command: $command"; continue; }
            foreach (['web','text'] as $interface) {
                if (($row['interfaces'][$interface]['status'] ?? null) !== 'unavailable'
                    && !in_array($definition['confirmation'], $row['interfaces'][$interface]['guards'] ?? [], true)) {
                    $errors[] = "$command: $interface omits registry proof";
                }
            }
            if (($row['parameters'] ?? null) !== $definition['parameters'] || ($row['proof'] ?? null) !== $definition['confirmation']
                || ($row['permission'] ?? null) !== $definition['permission'] || ($row['result'] ?? null) !== $definition['result']
                || ($row['protocol_interfaces'] ?? null) !== $definition['interfaces']) { $errors[] = "$command: registry contract drift"; }
        }
        foreach (array_diff(array_keys($commands), array_keys(Registry::describe())) as $command) { $errors[] = "Unknown command mapping: $command"; }
        return $errors;
    }

    private static function excess(string $id, string $name, array $lower, array $upper): array
    {
        $errors = [];
        foreach (self::DIMENSIONS as $dimension) {
            if ($dimension === 'guards') {
                if (array_diff($upper[$dimension] ?? [], $lower[$dimension] ?? [])) { $errors[] = "$id: $name weakens required guards"; }
                continue;
            }
            if (array_diff($lower[$dimension] ?? [], $upper[$dimension] ?? [])) { $errors[] = "$id: $name exceeds $dimension coverage"; }
        }
        foreach ($lower['formats'] ?? [] as $format) {
            if (array_diff($lower['format_fields'][$format] ?? [], $upper['format_fields'][$format] ?? [])) {
                $errors[] = "$id: $name exceeds $format field coverage";
            }
        }
        return $errors;
    }

    /** Planned gaps are visible, but never mistaken for enabled capabilities. */
    public static function gaps(array $catalogue): array
    {
        $gaps = [];
        foreach ($catalogue['capabilities'] as $row) {
            $web = $row['interfaces']['web'];
            $telegram = $row['interfaces']['telegram'];
            if ($telegram['status'] === 'planned' && ($web['status'] !== 'implemented'
                || self::excess($row['id'], 'Telegram', $telegram, $web))) {
                $gaps[] = ['id'=>$row['id'], 'backlog'=>$row['backlog'] ?? [], 'web_status'=>$web['status'],
                    'missing'=>self::excess($row['id'], 'Telegram', $telegram, $web)];
            }
        }
        return $gaps;
    }
}
