<?php

namespace App\Support\Print;

/**
 * The Pull-Out Form (step 8.2b): a PROVISIONAL one-page form, because MMS has no such form yet (PHASE-8-PLAN M12). It has the
 * hospital header with both seals like the PAR and the ICS, the PO, the supplier, the reason, a table of the items released to the
 * supplier, and three signature blocks (Released by, Received by the supplier's representative, Noted by). It prints only what the
 * system holds; a form number, names and anything else not in config/mms.php "replacement.print" stay EMPTY. When the layout is
 * confirmed by MMS, only this class and that config block change.
 */
final class PullOutForm
{
    private const ROW_H = 16.0;

    private const LEAD = 10.0;

    public function __construct(private Fonts $fonts, private string $assets) {}

    /** @return array{html:string,pages:int,warnings:list<string>} */
    public function build(array $vm, array $paper): array
    {
        [$cw, $innerH] = Paper::inner($paper);
        $warnings = [];

        $gw = $cw - 1.4;
        $shares = [11, 10, 41, 16, 22];
        $colW = array_map(static fn (int $s): float => round($gw * $s / 100, 2), $shares);
        $colW[4] = round($gw - array_sum(array_slice($colW, 0, 4)), 2);

        $capacity = (float) $vm['max_rows'] * self::ROW_H;
        $used = 0.0;
        $rows = '';
        $shown = 0;

        foreach ($vm['items'] as $item) {
            $lines = array_slice($this->fonts->wrap($item['description'], $colW[2] - 8, Fonts::SANS, false, 8.0), 0, 2);
            $h = max(self::ROW_H, count($lines) * self::LEAD + 6);

            if ($used + $h > $capacity) {
                break;
            }

            $rows .= Ab::row($colW, [
                ['h' => Html::e($item['qty']), 'st' => 'text-align:center', 'pt' => 3],
                ['h' => Html::e($item['unit']), 'st' => 'text-align:center;font-size:7pt', 'pt' => 3],
                ['h' => Html::lines($lines, '', self::LEAD), 'st' => 'font-size:8pt', 'pl' => 4, 'pr' => 4, 'pt' => 2],
                ['h' => Html::e($item['iar']), 'st' => 'text-align:center;font-size:7pt', 'pt' => 3],
                ['h' => Html::e($item['remarks']), 'st' => 'font-size:7pt', 'pl' => 3, 'pr' => 3, 'pt' => 3],
            ], $h);

            $used += $h;
            $shown++;
        }

        $left = count($vm['items']) - $shown;

        if ($left > 0) {
            $warnings[] = "{$left} more item(s) did not fit on the form and are not printed.";
        }

        // Fill the rest of the table with empty rows, so the form looks the same whatever the number of items.
        for ($y = $used; $y + self::ROW_H <= $capacity; $y += self::ROW_H) {
            $rows .= Ab::row($colW, array_map(static fn () => ['h' => ''], $colW), self::ROW_H);
        }

        $head = Ab::row($colW, [
            ['h' => 'Quantity', 'st' => 'text-align:center', 'pt' => 8],
            ['h' => 'Unit', 'st' => 'text-align:center', 'pt' => 8],
            ['h' => 'Description', 'st' => 'text-align:center', 'pt' => 8],
            ['h' => 'IAR No.', 'st' => 'text-align:center', 'pt' => 8],
            ['h' => 'Remarks', 'st' => 'text-align:center', 'pt' => 8],
        ], 24.0, true);

        $o = PropertyFormParts::header($cw, $vm['header'], $vm['title'], $this->assets);

        if ($vm['provisional']) {
            $o .= Ab::d(0, 82, $cw, 10, '<i>'.Html::e($vm['provisional_text']).'</i>', 'text-align:center;font-size:7pt');
        }

        // Entity, form number, supplier, PO, date and reference
        $o .= Ab::d(0, 100, 70, null, 'Entity Name:', 'font-size:8pt;white-space:nowrap')
            .Ab::d(66, 100, $cw * 0.55, null, Html::e($vm['entity']), 'font-size:8pt;font-weight:bold;white-space:nowrap')
            .Ab::d($cw * 0.6, 100, 60, null, 'Form No.:', 'font-size:8pt;white-space:nowrap')
            .Ab::d($cw * 0.6 + 46, 100, $cw * 0.4 - 46, null, Html::e($vm['form_number']), 'font-size:8.5pt;font-weight:bold;white-space:nowrap')
            .Ab::line($cw * 0.6 + 46, 111, $cw * 0.4 - 46)
            .Ab::d(0, 118, 70, null, 'Supplier:', 'font-size:8pt;white-space:nowrap')
            .Ab::d(66, 118, $cw * 0.55, null, Html::e($vm['supplier']), 'font-size:8pt;font-weight:bold;white-space:nowrap')
            .Ab::d($cw * 0.6, 118, 60, null, 'Date:', 'font-size:8pt;white-space:nowrap')
            .Ab::d($cw * 0.6 + 46, 118, $cw * 0.4 - 46, null, Html::e($vm['date']), 'font-size:8.5pt;font-weight:bold;white-space:nowrap')
            .Ab::line($cw * 0.6 + 46, 129, $cw * 0.4 - 46)
            .Ab::d(0, 136, 70, null, 'PO No.:', 'font-size:8pt;white-space:nowrap')
            .Ab::d(66, 136, $cw * 0.55, null, Html::e($vm['po_number']), 'font-size:8pt;font-weight:bold;white-space:nowrap')
            .Ab::d($cw * 0.6, 136, 60, null, 'Reference:', 'font-size:8pt;white-space:nowrap')
            .Ab::d($cw * 0.6 + 46, 136, $cw * 0.4 - 46, null, Html::e($vm['reference']), 'font-size:8pt;white-space:nowrap')
            .Ab::line($cw * 0.6 + 46, 147, $cw * 0.4 - 46);

        // Reason (up to three lines)
        $reason = array_slice($this->fonts->wrap($vm['reason'], $cw - 76, Fonts::SANS, false, 8.0), 0, 3);
        $o .= Ab::d(0, 156, 70, null, 'Reason:', 'font-size:8pt;white-space:nowrap')
            .Ab::d(66, 156, $cw - 66, 34, Html::lines($reason, '', self::LEAD), 'font-size:8pt');

        $tableY = 198.0;
        $o .= Ab::d(0.7, $tableY, $gw, null, $head.'<div style="font-size:8pt;font-weight:normal">'.$rows.'</div>', 'font-size:7pt;font-weight:bold');

        $afterTable = $tableY + 24.0 + $capacity;
        $o .= Ab::d(0, $afterTable + 12, $cw, null, Html::e($vm['statement']), 'font-size:8pt');

        // Three signature blocks side by side; the names are written by hand unless config gives them.
        $by = $afterTable + 36;
        $bw = $cw / 3;
        $o .= Ab::d(0, $by, $bw, null, '<b>Released by:</b>', 'font-size:8pt;text-align:center')
            .PropertyFormParts::sign(0, $by + 6, $bw, $vm['released_by']['name'], 'Signature Over Printed Name', $vm['released_by']['title'], 'Position/Office')
            .PropertyFormParts::dateLine(0, $by + 6 + 104, $bw)
            .Ab::d($bw, $by, $bw, null, '<b>Received by (Supplier\'s representative):</b>', 'font-size:8pt;text-align:center')
            .PropertyFormParts::sign($bw, $by + 6, $bw, '', 'Signature Over Printed Name', '', 'Position / Company')
            .PropertyFormParts::dateLine($bw, $by + 6 + 104, $bw)
            .Ab::d($bw * 2, $by, $bw, null, '<b>Noted by:</b>', 'font-size:8pt;text-align:center')
            .PropertyFormParts::sign($bw * 2, $by + 6, $bw, $vm['noted_by']['name'], 'Signature Over Printed Name', $vm['noted_by']['title'], 'Position/Office')
            .PropertyFormParts::dateLine($bw * 2, $by + 6 + 104, $bw);

        if ($vm['provisional']) {
            $o .= PropertyFormParts::footer($cw, $innerH - 12, $vm['provisional_text']);
        }

        return ['html' => Html::wrapDoc(PropertyFormParts::page($cw, $innerH, $o), $vm['doc_title'], $this->fonts->fontFaceCss()), 'pages' => 1, 'warnings' => $warnings];
    }
}
