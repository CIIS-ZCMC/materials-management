<?php

namespace App\Support\Print;

/**
 * The IAR Transmittal, form ZCMC-F-MM-35 Rev. 1 (step 7.2b): a dated list of DVs going to COA with the columns SUPPLIER, ORS/BURS,
 * P.O NO., AMOUNT and REMARKS. As in the workbook, the date and the column headings repeat on every page, and every page ends
 * with "Received By" and the form number. Own pagination (Paginator); nothing is left to the PDF engine.
 *
 * View model: header (4 lines), date ("APRIL 16, 2026"), rows [supplier, ors, po, amount_cents, remarks], form [no, revision, effectivity].
 */
final class TransmittalForm
{
    private const FS = 7.5;
    private const LEAD = 9.0;
    private const MIN_ROW = 16.0;
    private const TOP = 128.0;      // first row of the table
    private const FOOT = 58.0;      // room kept at the bottom for "Received By" and the form line

    public function __construct(private Fonts $fonts, private string $assets) {}

    /** @return array{html:string,pages:int,warnings:list<string>} */
    public function build(array $vm, array $paper): array
    {
        [$cw, $innerH] = Paper::inner($paper);
        $gw = $cw - 1.4;
        $shares = [0.35, 0.25, 0.15, 0.13];
        $col = array_map(static fn (float $s): float => round($gw * $s, 2), $shares);
        $col[] = round($gw - array_sum($col), 2);

        // Height of every row: the tallest wrapped cell.
        $prepared = [];
        $heights = [];
        foreach ($vm['rows'] as $row) {
            $cells = [
                $this->fonts->wrap((string) $row['supplier'], $col[0] - 8, Fonts::SANS, false, self::FS),
                $this->fonts->wrap((string) $row['ors'], $col[1] - 8, Fonts::SANS, false, self::FS),
                $this->fonts->wrap((string) $row['po'], $col[2] - 8, Fonts::SANS, false, self::FS),
                [PrintFormat::money((int) $row['amount_cents'])],
                $this->fonts->wrap((string) $row['remarks'], $col[4] - 8, Fonts::SANS, false, self::FS),
            ];
            $lines = max(array_map('count', $cells));
            $prepared[] = $cells;
            $heights[] = max(self::MIN_ROW, $lines * self::LEAD + 6);
        }

        $cap = $innerH - self::TOP - self::FOOT;
        $pages = Paginator::paginate($heights, $cap, $cap, 0.0);
        $count = count($pages);
        $warnings = [];
        $html = '';

        foreach ($pages as $n => $page) {
            $o = PropertyFormParts::header($cw, $vm['header'], 'IAR TRANSMITTAL', $this->assets);

            // Date, with its caption under it (E2 and E3 of the workbook).
            $o .= Ab::d($cw - 190, 80, 190, null, Html::e((string) $vm['date']), 'font-size:9pt;font-weight:bold;text-align:center;white-space:nowrap')
                .Ab::line($cw - 170, 92, 150)
                .Ab::d($cw - 190, 94, 190, null, 'DATE', 'font-size:7pt;text-align:center');

            $o .= Ab::d(0.7, 112, $gw, 16, Ab::row($col, array_map(
                static fn (string $t): array => ['h' => $t, 'st' => 'text-align:center;font-size:7.5pt;font-weight:bold', 'pt' => 4],
                ['SUPPLIER', 'ORS/BURS', 'P.O NO.', 'AMOUNT', 'REMARKS'],
            ), 16, true));

            $y = self::TOP;
            foreach ($page['items'] as $i) {
                $c = $prepared[$i];
                $h = $heights[$i];
                $o .= Ab::d(0.7, $y, $gw, $h, Ab::row($col, [
                    ['h' => Html::lines($c[0], '', self::LEAD), 'st' => 'font-size:'.self::FS.'pt', 'pl' => 4, 'pt' => 3],
                    ['h' => Html::lines($c[1], '', self::LEAD), 'st' => 'font-size:'.self::FS.'pt', 'pl' => 4, 'pt' => 3],
                    ['h' => Html::lines($c[2], '', self::LEAD), 'st' => 'font-size:'.self::FS.'pt', 'pl' => 4, 'pt' => 3],
                    ['h' => Html::lines($c[3], '', self::LEAD), 'st' => 'font-size:'.self::FS.'pt;text-align:right', 'pr' => 4, 'pt' => 3],
                    ['h' => Html::lines($c[4], '', self::LEAD), 'st' => 'font-size:'.self::FS.'pt;font-weight:bold', 'pl' => 4, 'pt' => 3],
                ], $h));
                $y += $h;
            }

            if ($page['overflow']) {
                $warnings[] = 'A row is taller than a whole page and was clipped.';
            }

            // Footer of every page: Received By, form number, revision, effectivity (page x of y when there are several).
            $fy = $innerH - self::FOOT + 6;
            $o .= Ab::d($cw * 0.45, $fy, $cw * 0.55, null, 'Received By: ______________________________________________', 'font-size:8pt;white-space:nowrap')
                .Ab::d(0, $fy + 34, $cw * 0.35, null, Html::e($vm['form']['no']), 'font-size:7pt;white-space:nowrap')
                .Ab::d($cw * 0.35, $fy + 34, $cw * 0.3, null, Html::e('Rev. '.$vm['form']['revision'].($count > 1 ? '   ·   Page '.($n + 1).' of '.$count : '')), 'font-size:7pt;text-align:center;white-space:nowrap')
                .Ab::d($cw * 0.65, $fy + 34, $cw * 0.35, null, Html::e('Effectivity Date: '.$vm['form']['effectivity']), 'font-size:7pt;text-align:right;white-space:nowrap');

            $html .= '<div'.($n > 0 ? ' style="page-break-before:always"' : '').'>'.PropertyFormParts::page($cw, $innerH, $o).'</div>';
        }

        return ['html' => Html::wrapDoc($html, (string) $vm['title'], $this->fonts->fontFaceCss()), 'pages' => $count, 'warnings' => array_values(array_unique($warnings))];
    }
}
