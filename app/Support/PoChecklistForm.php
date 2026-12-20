<?php

namespace App\Support;

use App\Models\PurchaseOrder;
use Illuminate\Support\Carbon;

/**
 * Step 4.8c: which Procurement checklist a PO uses (the LEFT half of the office form ZCMC-F-ACCTG-06).
 * The ONLY class that reads config mms.procurement_checklists. PROVISIONAL (every rule is in config).
 *
 * Choice, in this order:
 *   1. the form a person picked on the PO (purchase_orders.procurement_form), if it still exists in config;
 *   2. otherwise the family from the mode of procurement (mode_map; no mode or an unknown one = fallback_family),
 *      then the revision from the PO date: the newest form of the family that was already in force on that date
 *      (a PO date before every revision gets the oldest form; no PO date gets the newest).
 * Nothing here is stored except the person's pick.
 */
final class PoChecklistForm
{
    /**
     * @return array{key: string, family: string, label: string, title: string, form_no: string|null, revision: string|null, effectivity: string|null, footnote: string|null, mode: string|null, fallback: bool, chosen: bool, why: string, items: list<array{key: string, label: string, required: bool, maps_to: string|null}>}
     */
    public static function resolve(PurchaseOrder $po): array
    {
        $forms = self::forms();
        $mode = trim((string) ($po->mode_of_procurement ?? ''));
        $pick = trim((string) ($po->procurement_form ?? ''));

        $family = self::familyFor($mode);
        $fallback = $family === null;
        $family ??= (string) config('mms.procurement_checklists.fallback_family', 'competitive');

        if ($pick !== '' && isset($forms[$pick])) {
            $key = $pick;
            $chosen = true;
            $why = 'Chosen on this PO.';
        } else {
            $key = self::byDate($forms, $family, $po->po_date) ?? (string) array_key_first($forms);
            $chosen = false;
            $why = $fallback
                ? 'The PO has no mode of procurement with its own form, so the Competitive form is used.'
                : "Form chosen by the mode ({$mode}) and the PO date.";
        }

        $form = $forms[$key] ?? ['items' => []];
        $revision = isset($form['revision']) ? (string) $form['revision'] : null;
        $effectivity = isset($form['effectivity']) ? (string) $form['effectivity'] : null;
        $label = (string) ($form['label'] ?? 'Checklist for Alternative Procurement');

        return [
            'key' => $key,
            'family' => (string) ($form['family'] ?? ''),
            'label' => $label,
            'title' => $label.($revision !== null ? ", Rev {$revision}" : '').($effectivity !== null ? ", effective {$effectivity}" : ''),
            'form_no' => isset($form['form_no']) ? (string) $form['form_no'] : null,
            'revision' => $revision,
            'effectivity' => $effectivity,
            'footnote' => isset($form['footnote']) ? (string) $form['footnote'] : null,
            'mode' => $mode === '' ? null : $mode,
            'fallback' => $fallback && ! $chosen,
            'chosen' => $chosen,
            'why' => $why,
            'items' => self::items((array) ($form['items'] ?? [])),
        ];
    }

    /** @return list<array{key: string, label: string}> The forms a person may pick, newest first inside each family. */
    public static function options(): array
    {
        $options = [];

        foreach (self::forms() as $key => $form) {
            $rev = isset($form['revision']) ? ', Rev '.$form['revision'] : '';
            $options[] = ['key' => (string) $key, 'label' => self::shortName((string) ($form['family'] ?? ''), $key).$rev.(isset($form['effectivity']) ? " (effective {$form['effectivity']})" : '')];
        }

        return $options;
    }

    public static function exists(string $key): bool
    {
        return isset(self::forms()[$key]);
    }

    public static function name(string $key): string
    {
        $form = self::forms()[$key] ?? null;

        return $form === null ? $key : self::shortName((string) $form['family'], $key).(isset($form['revision']) ? ', Rev '.$form['revision'] : '');
    }

    public static function isSample(): bool
    {
        return (bool) config('mms.procurement_checklists.sample', true);
    }

    /** @return array<string, array<string, mixed>> */
    private static function forms(): array
    {
        return array_filter((array) config('mms.procurement_checklists.forms', []), 'is_array');
    }

    private static function familyFor(string $mode): ?string
    {
        if ($mode === '') {
            return null;
        }

        foreach ((array) config('mms.procurement_checklists.mode_map', []) as $text => $family) {
            if (mb_strtolower(trim((string) $text)) === mb_strtolower($mode)) {
                return (string) $family;
            }
        }

        return null;
    }

    /** @param  array<string, array<string, mixed>>  $forms */
    private static function byDate(array $forms, string $family, mixed $poDate): ?string
    {
        $inFamily = array_filter($forms, fn (array $form) => ($form['family'] ?? null) === $family);

        if ($inFamily === []) {
            return null;
        }

        // Newest first.
        uasort($inFamily, fn (array $a, array $b) => strcmp((string) ($b['effective_from'] ?? ''), (string) ($a['effective_from'] ?? '')));

        if ($poDate === null) {
            return (string) array_key_first($inFamily);
        }

        $date = Carbon::parse($poDate)->toDateString();

        foreach ($inFamily as $key => $form) {
            if ((string) ($form['effective_from'] ?? '') <= $date) {
                return (string) $key;
            }
        }

        return (string) array_key_last($inFamily);
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return list<array{key: string, label: string, required: bool, maps_to: string|null}>
     */
    private static function items(array $rows): array
    {
        $items = [];

        foreach ($rows as $row) {
            $key = is_array($row) ? (string) ($row['key'] ?? '') : '';

            if (preg_match('/^[a-z0-9_]{1,60}$/', $key) !== 1 || isset($items[$key])) {
                continue;
            }

            $label = trim((string) ($row['label'] ?? ''));
            $maps = trim((string) ($row['maps_to'] ?? ''));

            $items[$key] = [
                'key' => $key,
                'label' => $label !== '' ? $label : ucfirst(str_replace('_', ' ', $key)),
                'required' => (bool) ($row['required'] ?? true),
                'maps_to' => $maps === '' ? null : $maps,
            ];
        }

        return array_values($items);
    }

    private static function shortName(string $family, string $key): string
    {
        return match ($family) {
            'competitive' => 'Competitive',
            'small_value' => 'Small Value',
            default => ucfirst(str_replace('_', ' ', $family !== '' ? $family : $key)),
        };
    }
}
