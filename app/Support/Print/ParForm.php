<?php

namespace App\Support\Print;

/**
 * The Property Acknowledgment Receipt, form ZCMC-F-MM-01 Rev 2 (step 6.3). One A4 page. The same layout prints the
 * PAR (kind "par") and the Sub-PAR (kind "sub_par"): on the Sub-PAR the user's name and position go into the
 * Sub-PAR signature block. Only lays out the view model of PropertyPrintService; reads no database and no config.
 * Property Number and Fund Cluster are not held by the system and print empty.
 */
final class ParForm
{
    private const ROWS = 22;

    public function __construct(private Fonts $fonts, private string $assets) {}

    /** @return array{html:string,pages:int,warnings:list<string>} */
    public function build(array $vm, array $paper): array
    {
        [$cw, $innerH] = Paper::inner($paper);
        $warnings = [];

        $shares = [8.3, 7.1, 56.0, 19.9, 10.3, 18.9];
        $gw = $cw - 1.4;
        $colW = array_map(static fn (float $s): float => round($gw * $s / 120.5, 2), $shares);
        $colW[5] = round($gw - array_sum(array_slice($colW, 0, 5)), 2);

        $maxLines = (int) floor((self::ROWS * PropertyFormParts::ROW_H - 4) / PropertyFormParts::LEAD);
        $lines = [];
        foreach ($vm['description'] as $text) {
            foreach ($this->fonts->wrap($text, $colW[2] - 8, Fonts::SANS, false, 8.0) as $l) {
                $lines[] = $l;
            }
        }
        if (count($lines) > $maxLines) {
            $lines = array_slice($lines, 0, $maxLines);
            $warnings[] = 'The description is longer than the table and was cut.';
        }
        $itemH = max(PropertyFormParts::ROW_H, count($lines) * PropertyFormParts::LEAD + 4);

        $head = Ab::row($colW, [
            ['h' => 'Quantity', 'st' => 'text-align:center', 'pt' => 10],
            ['h' => 'Unit', 'st' => 'text-align:center', 'pt' => 10],
            ['h' => 'Description', 'st' => 'text-align:center', 'pt' => 10],
            ['h' => Html::lines(['Property', 'Number'], '', 9.0), 'st' => 'text-align:center', 'pt' => 5],
            ['h' => Html::lines(['Date', 'Acquired'], '', 9.0), 'st' => 'text-align:center', 'pt' => 5],
            ['h' => 'Amount', 'st' => 'text-align:center', 'pt' => 10],
        ], PropertyFormParts::HEAD_H, true);

        $item = Ab::row($colW, [
            ['h' => Html::e($vm['qty']), 'st' => 'text-align:center', 'pt' => 3],
            ['h' => Html::e($vm['unit']), 'st' => 'text-align:center;font-size:7pt', 'pt' => 3],
            ['h' => Html::lines($lines, '', PropertyFormParts::LEAD), 'st' => 'font-size:8pt', 'pl' => 4, 'pr' => 4, 'pt' => 2],
            ['h' => Html::e($vm['property_no']), 'st' => 'text-align:center;font-size:7pt', 'pt' => 3],
            ['h' => Html::e($vm['date_acquired']), 'st' => 'text-align:center;font-size:7pt', 'pt' => 3],
            ['h' => PrintFormat::money($vm['total']), 'st' => 'text-align:right', 'pr' => 4, 'pt' => 3],
        ], $itemH);

        $blanks = max(0, (int) floor((self::ROWS * PropertyFormParts::ROW_H - $itemH) / PropertyFormParts::ROW_H));
        $rows = $item;
        for ($i = 0; $i < $blanks; $i++) {
            $rows .= PropertyFormParts::blankRow($colW, PropertyFormParts::ROW_H);
        }

        $isSub = $vm['kind'] === 'sub_par';
        $tableY = 128.0;
        $bottomY = $tableY + PropertyFormParts::HEAD_H + self::ROWS * PropertyFormParts::ROW_H + 12;
        $left = $cw * 0.45;
        $rx = $cw * 0.5;
        $rw = $cw * 0.5;

        $o = PropertyFormParts::header($cw, $vm['header'], 'PROPERTY ACKNOWLEDGMENT RECEIPT', $this->assets);
        $o .= PropertyFormParts::info($cw, $vm['entity'], $vm['fund_cluster'], $isSub ? 'Sub-PAR No.:' : 'PAR No.:', $vm['number'], 92);
        $o .= Ab::d(0.7, $tableY, $gw, null, $head.'<div style="font-size:8pt;font-weight:normal">'.$rows.'</div>', 'font-size:7pt;font-weight:bold');

        $o .= Ab::d(0, $bottomY, 80, null, '<b>Received by:</b>', 'font-size:8pt')
            .Ab::d($rx, $bottomY, 80, null, '<b>Issued by:</b>', 'font-size:8pt');

        // PAR block (the PAR names the accountable officer by hand; the system does not hold the name)
        $y1 = $bottomY + 14;
        $o .= Ab::d(0, $y1 + 30, 40, null, 'PAR:', 'font-size:8pt;font-weight:bold')
            .PropertyFormParts::sign(24, $y1, $left - 24, '', 'Signature of Accountable Officer Over Printed Name', '', 'Position/Office')
            .PropertyFormParts::sign($rx, $y1, $rw, $vm['issuer']['name'], 'Signature over Printed Name', $vm['issuer']['title'], 'Position/Office')
            .PropertyFormParts::dateLine($rx, $y1 + 104, $rw);

        // Sub-PAR block (filled only on the Sub-PAR printout)
        $y2 = $y1 + 118;
        $o .= Ab::d(0, $y2 + 30, 50, null, 'Sub-PAR:', 'font-size:8pt;font-weight:bold')
            .PropertyFormParts::sign(52, $y2, $left - 52, $isSub ? $vm['user']['name'] : '', 'Signature of Accountable Officer Over Printed Name', $isSub ? $vm['user']['position'] : '', 'Position/Office')
            .PropertyFormParts::dateLine(52, $y2 + 104, $left - 52);

        $o .= PropertyFormParts::footer($cw, $innerH - 14, $vm['footer']);

        return ['html' => Html::wrapDoc(PropertyFormParts::page($cw, $innerH, $o), $vm['title'], $this->fonts->fontFaceCss()), 'pages' => 1, 'warnings' => $warnings];
    }
}
