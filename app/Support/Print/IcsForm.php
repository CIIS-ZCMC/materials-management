<?php

namespace App\Support\Print;

/**
 * The Inventory Custodian Slip, form ZCMC-F-MM-04 Rev 2 (step 6.3). One A4 page. Fund Cluster, Inventory Item No.,
 * Est. Useful Life, the Note and the Sub-ICS block are not held by the system and print empty.
 */
final class IcsForm
{
    private const ROWS = 25;

    public function __construct(private Fonts $fonts, private string $assets) {}

    /** @return array{html:string,pages:int,warnings:list<string>} */
    public function build(array $vm, array $paper): array
    {
        [$cw, $innerH] = Paper::inner($paper);
        $warnings = [];

        $shares = [6.7, 12.1, 12.7, 13.7, 45.5, 21.4, 8.7];
        $gw = $cw - 1.4;
        $colW = array_map(static fn (float $s): float => round($gw * $s / 120.8, 2), $shares);
        $colW[6] = round($gw - array_sum(array_slice($colW, 0, 6)), 2);

        $maxLines = (int) floor(((self::ROWS - 1) * PropertyFormParts::ROW_H - 4) / PropertyFormParts::LEAD);
        $lines = [];
        foreach ($vm['description'] as $text) {
            foreach ($this->fonts->wrap($text, $colW[4] - 8, Fonts::SANS, false, 8.0) as $l) {
                $lines[] = $l;
            }
        }
        if (count($lines) > $maxLines) {
            $lines = array_slice($lines, 0, $maxLines);
            $warnings[] = 'The description is longer than the table and was cut.';
        }
        $itemH = max(PropertyFormParts::ROW_H, count($lines) * PropertyFormParts::LEAD + 4);

        $costW = $colW[2] + $colW[3];
        $costHead = Ab::d(0, 3, $costW - 1, 10, 'Amount', 'text-align:center')
            .Ab::line(0, 15, $costW - 1)
            .Ab::d(0, 17, $colW[2], 10, 'Unit Cost', 'text-align:center')
            .Ab::d($colW[2], 17, $colW[3] - 1, 10, 'Total Cost', 'text-align:center')
            .Ab::d($colW[2] - 0.3, 15, 0.6, 12, '', 'border-left:0.6pt solid #000');
        $head = Ab::row($colW, [
            ['h' => 'Quantity', 'st' => 'text-align:center', 'pt' => 10],
            ['h' => 'Unit', 'st' => 'text-align:center', 'pt' => 10],
            ['h' => $costHead, 'span' => 2, 'st' => 'position:absolute'],
            ['h' => 'Description', 'st' => 'text-align:center', 'pt' => 10],
            ['h' => Html::lines(['Inventory', 'Item No.'], '', 9.0), 'st' => 'text-align:center', 'pt' => 5],
            ['h' => Html::lines(['Est. Useful', 'Life (Year)'], '', 8.0), 'st' => 'text-align:center;font-size:6.5pt', 'pt' => 5],
        ], PropertyFormParts::HEAD_H, true);

        $item = Ab::row($colW, [
            ['h' => Html::e($vm['qty']), 'st' => 'text-align:center', 'pt' => 3],
            ['h' => Html::e($vm['unit']), 'st' => 'text-align:center;font-size:7pt', 'pt' => 3],
            ['h' => PrintFormat::money($vm['unit_cost']), 'st' => 'text-align:right', 'pr' => 4, 'pt' => 3],
            ['h' => PrintFormat::money($vm['total']), 'st' => 'text-align:right', 'pr' => 4, 'pt' => 3],
            ['h' => Html::lines($lines, '', PropertyFormParts::LEAD), 'st' => 'font-size:8pt', 'pl' => 4, 'pr' => 4, 'pt' => 2],
            ['h' => Html::e($vm['inventory_no']), 'st' => 'text-align:center;font-size:7pt', 'pt' => 3],
            ['h' => Html::e($vm['useful_life']), 'st' => 'text-align:center;font-size:7pt', 'pt' => 3],
        ], $itemH);
        $marker = Ab::row($colW, [
            ['h' => ''], ['h' => ''], ['h' => ''], ['h' => ''],
            ['h' => str_repeat('x--', 14).'x', 'st' => 'text-align:center;white-space:nowrap;font-size:7pt', 'pt' => 3],
            ['h' => ''], ['h' => ''],
        ], PropertyFormParts::ROW_H);

        $blanks = max(0, (int) floor((self::ROWS * PropertyFormParts::ROW_H - $itemH - PropertyFormParts::ROW_H) / PropertyFormParts::ROW_H));
        $rows = $item.$marker;
        for ($i = 0; $i < $blanks; $i++) {
            $rows .= PropertyFormParts::blankRow($colW, PropertyFormParts::ROW_H);
        }

        $tableY = 128.0;
        $by = $tableY + PropertyFormParts::HEAD_H + self::ROWS * PropertyFormParts::ROW_H + 10;
        $lx = 0.0;
        $lw = $cw * 0.46;
        $rx = $cw * 0.5;
        $rw = $cw * 0.5;

        $o = PropertyFormParts::header($cw, $vm['header'], 'INVENTORY CUSTODIAN SLIP', $this->assets);
        $o .= PropertyFormParts::info($cw, $vm['entity'], $vm['fund_cluster'], 'ICS No:', $vm['number'], 92);
        $o .= Ab::d(0.7, $tableY, $gw, null, $head.'<div style="font-size:8pt;font-weight:normal">'.$rows.'</div>', 'font-size:7pt;font-weight:bold');

        // left: Note box, then "Received from" (the issuer)
        $o .= Ab::d(0, $by + 2, 30, null, 'Note:', 'font-size:8pt')
            .Ab::d(32, $by, $lw - 32, 46, '', 'border:0.6pt solid #000')
            .Ab::d(0, $by + 56, 90, null, '<b>Received from:</b>', 'font-size:8pt')
            .PropertyFormParts::sign($lx + 24, $by + 54, $lw - 24, $vm['issuer']['name'], 'Signature Over Printed Name', $vm['issuer']['title'], 'Position/Office')
            .PropertyFormParts::dateLine($lx + 24, $by + 54 + 104, $lw - 24);

        // right: "Received by" (ICS) and the Sub-ICS block, both signed by hand
        $o .= Ab::d($rx, $by, 90, null, '<b>Received by:</b>', 'font-size:8pt')
            .Ab::d($rx, $by + 14, 40, null, 'ICS:', 'font-size:8pt;font-weight:bold')
            .PropertyFormParts::sign($rx + 24, $by + 8, $rw - 24, '', 'Signature of Accountable Officer Over Printed Name', '', 'Position/Office')
            .Ab::d($rx, $by + 118, 60, null, 'Sub-ICS:', 'font-size:8pt;font-weight:bold')
            .PropertyFormParts::sign($rx + 24, $by + 112, $rw - 24, '', 'Signature of Accountable Officer Over Printed Name', '', 'Position/Office')
            .PropertyFormParts::dateLine($rx + 24, $by + 112 + 104, $rw - 24);

        $o .= PropertyFormParts::footer($cw, $innerH - 12, $vm['footer']);

        return ['html' => Html::wrapDoc(PropertyFormParts::page($cw, $innerH, $o), $vm['title'], $this->fonts->fontFaceCss()), 'pages' => 1, 'warnings' => $warnings];
    }
}
