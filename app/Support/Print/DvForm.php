<?php

namespace App\Support\Print;

/**
 * The Disbursement Voucher, form ZCMC-F-ACCTG-01 Rev. 1 (step 7.2b). One A4 page per DV. Only lays out the view model of
 * DvPrintService; it reads no database and no config. Every cell is placed by us in pt (see Ab), like the property forms.
 *
 * The workbook has eight variants of this voucher on one sheet (with and without retention, VAT, non-VAT, tax-exempt). They are ONE
 * layout here: the "LESS ..." lines come from the DV's own deduction rows, so every variant is just a different set of rows.
 *
 * Printed EMPTY (the system does not hold them): the "f." Certificate of Availability of Funds number, B. Accounting Entry, the
 * ticks of C, every signature and date, E. Receipt of Payee and the JEV No. Responsibility Center and MFO/PAP print only what was
 * typed on the DV.
 */
final class DvForm
{
    private bool $cut = false;

    public function __construct(private Fonts $fonts, private string $assets) {}

    /** @return array{html:string,pages:int,warnings:list<string>} */
    public function build(array $vm, array $paper): array
    {
        [$cw, $innerH] = Paper::inner($paper);
        $this->cut = false;
        $warnings = [];

        $gw = $cw - 1.4;
        $col = [62.0, 230.0, 70.0, 70.0, 0.0];
        $col[4] = round($gw - array_sum(array_slice($col, 0, 4)), 2);
        $wLeft = $col[0] + $col[1];                 // the C. Certified half
        $wRight = $gw - $wLeft;                     // the D. Approved half

        $o = PropertyFormParts::header($cw, $vm['header'], 'DISBURSEMENT VOUCHER', $this->assets);

        // Fund Cluster, Date and DV No. at the right of the title.
        $bx = $cw - 175;
        foreach ([['Fund Cluster:', $vm['fund_cluster'], 58.0], ['Date:', $vm['date'], 72.0], ['DV No.:', $vm['number'], 86.0]] as [$label, $value, $y]) {
            $o .= Ab::d($bx, $y, 56, null, Html::e($label), 'font-size:8pt;white-space:nowrap')
                .Ab::d($bx + 54, $y, 120, null, Html::e($this->fit((string) $value, 118, 8.5, true)), 'font-size:8.5pt;font-weight:bold;white-space:nowrap')
                .Ab::line($bx + 54, $y + 11, 120);
        }

        $y = 104.0;
        $put = function (string $row, float $h) use (&$o, &$y, $gw): void {
            $o .= Ab::d(0.7, $y, $gw, $h, $row);
            $y += $h;
        };

        // Mode of payment
        $modes = ['mds_check' => ['MDS Check', 8.0], 'commercial_check' => ['Commercial Check', 80.0], 'ada' => ['ADA', 172.0], 'others' => ['Others (Please Specify)', 212.0]];
        $modeHtml = '';
        foreach ($modes as $key => [$text, $x]) {
            $modeHtml .= $this->box($x, 8, $vm['mode'] === $key).Ab::d($x + 10, 7, 120, null, Html::e($text), 'font-size:7.5pt;white-space:nowrap');
        }
        $modeHtml .= Ab::d(322, 7, 104, null, Html::e($this->fit((string) $vm['mode_other'], 102, 7.5)), 'font-size:7.5pt;white-space:nowrap').Ab::line(322, 17, 104);
        $put(Ab::row($col, [
            ['h' => 'Mode of Payment', 'st' => 'font-size:6.5pt;font-weight:bold', 'pl' => 3, 'pt' => 8],
            ['h' => $modeHtml, 'span' => 4],
        ], 24, true), 24);

        // Payee, TIN, ORS/BURS
        $put(Ab::row($col, [
            ['h' => 'Payee', 'st' => 'font-size:6.5pt;font-weight:bold', 'pl' => 3, 'pt' => 9],
            ['h' => Ab::d(4, 10, 224, null, Html::e($this->fit($vm['payee']['name'], 222, 8.5, true)), 'font-size:8.5pt;font-weight:bold;white-space:nowrap'), 'span' => 1],
            ['h' => Ab::d(4, 2, 130, null, 'TIN/Employee No.', 'font-size:6.5pt;white-space:nowrap').Ab::d(4, 12, 132, null, Html::e($this->fit($vm['payee']['tin'], 130, 8)), 'font-size:8pt;white-space:nowrap'), 'span' => 2],
            ['h' => Ab::d(4, 2, 110, null, 'ORS/BURS No.', 'font-size:6.5pt;white-space:nowrap').Ab::d(4, 12, 110, null, Html::e($this->fit($vm['ors'], 108, 7)), 'font-size:7pt;white-space:nowrap')],
        ], 28), 28);

        // Address
        $put(Ab::row($col, [
            ['h' => 'Address', 'st' => 'font-size:6.5pt;font-weight:bold', 'pl' => 3, 'pt' => 5],
            ['h' => Ab::d(4, 4, $gw - $col[0] - 8, null, Html::e($this->fit($vm['payee']['address'], $gw - $col[0] - 10, 8)), 'font-size:8pt;white-space:nowrap'), 'span' => 4],
        ], 18), 18);

        // Particulars header
        $put(Ab::row($col, [
            ['h' => 'Particulars', 'span' => 2, 'st' => 'text-align:center;font-size:7.5pt;font-weight:bold', 'pt' => 5],
            ['h' => 'Responsibility Center', 'st' => 'text-align:center;font-size:6pt;font-weight:bold', 'pt' => 6],
            ['h' => 'MFO/PAP', 'st' => 'text-align:center;font-size:6.5pt;font-weight:bold', 'pt' => 6],
            ['h' => 'Amount', 'st' => 'text-align:center;font-size:7.5pt;font-weight:bold', 'pt' => 5],
        ], 18), 18);

        // Particulars body: text and a. to f., the deduction labels, the amounts
        $particulars = '';
        $lines = $this->fonts->wrap((string) $vm['particulars'], $wLeft - 12, Fonts::SANS, false, 8.0);
        if (count($lines) > 3) {
            $lines = array_slice($lines, 0, 3);
            $warnings[] = 'The particulars are longer than the voucher and were cut.';
        }
        $particulars .= Ab::d(6, 6, $wLeft - 12, null, Html::lines($lines, '', 10.0), 'font-size:8pt');
        $items = [
            ['a.', 'PR #', $vm['pr_no']],
            ['b.', 'P.O No.', $vm['po_no']],
            ['c.', 'Invoice No.', $vm['invoices']],
            ['d.', 'ORS/BURS No.', $vm['ors']],
            ['e.', 'Inspection and Acceptance Report', $vm['iars']],
            ['f.', 'Certificate of Availability of Funds', ''],
        ];
        foreach ($items as $i => [$letter, $label, $value]) {
            $ly = 46 + $i * 13;
            $particulars .= Ab::d(6, $ly, 10, null, $letter, 'font-size:7.5pt')
                .Ab::d(16, $ly, 118, null, Html::e($label), 'font-size:7.5pt;white-space:nowrap')
                .Ab::d(126, $ly, 6, null, ':', 'font-size:7.5pt')
                .Ab::d(134, $ly, $wLeft - 138, null, Html::e($this->fit((string) $value, $wLeft - 140, 7.5)), 'font-size:7.5pt;white-space:nowrap');
        }

        $middle = Ab::d(2, 6, 66, null, Html::e($this->fit($vm['responsibility_center'], 64, 7.5)), 'font-size:7.5pt;white-space:nowrap')
            .Ab::d(72, 6, 66, null, Html::e($this->fit($vm['mfo_pap'], 64, 7.5)), 'font-size:7.5pt;white-space:nowrap');
        $amounts = Ab::d(0, 6, $col[4] - 8, null, PrintFormat::money($vm['gross']), 'font-size:8.5pt;text-align:right;white-space:nowrap');

        $deductions = $vm['deductions'];
        $max = (int) $vm['deduction_lines'];
        if (count($deductions) > $max) {
            $warnings[] = (count($deductions) - $max).' deduction row(s) did not fit on the voucher and were cut.';
            $deductions = array_slice($deductions, 0, $max);
        }
        foreach ($deductions as $i => $d) {
            $ly = 46 + $i * 13;
            $middle .= Ab::d(2, $ly, 134, null, Html::e($this->fit('LESS '.$d['label'], 132, 7)), 'font-size:7pt;white-space:nowrap');
            $amounts .= Ab::d(0, $ly, $col[4] - 8, null, PrintFormat::money($d['amount_cents']), 'font-size:8.5pt;text-align:right;white-space:nowrap');
        }

        $put(Ab::row($col, [
            ['h' => $particulars, 'span' => 2],
            ['h' => $middle, 'span' => 2],
            ['h' => $amounts],
        ], 128), 128);

        // Amount due
        $put(Ab::row($col, [
            ['h' => 'Amount Due', 'span' => 4, 'st' => 'font-size:8pt;font-weight:bold', 'pl' => 6, 'pt' => 5],
            ['h' => Ab::d(0, 5, $col[4] - 8, null, PrintFormat::money($vm['due']), 'font-size:9pt;font-weight:bold;text-align:right;white-space:nowrap')],
        ], 20), 20);

        // A. Certified (requisitioner / end-user)
        $put(Ab::row($col, [
            ['h' => '<b>A.</b>&nbsp; <b>Certified:</b> Expenses/Cash Advance necessary, lawful and incurred under my direct supervision.', 'span' => 5, 'st' => 'font-size:7.5pt', 'pl' => 6, 'pt' => 4],
        ], 16), 16);
        $put(Ab::row($col, [
            ['h' => Ab::d(0, 26, $gw - 2, null, Html::e($this->fit($vm['end_user'], $gw - 20, 8.5, true)), 'font-size:8.5pt;font-weight:bold;text-align:center;white-space:nowrap')
                .Ab::line($gw * 0.3, 38, $gw * 0.4).Ab::d(0, 40, $gw - 2, null, 'Requisitioner / End-User', 'font-size:6.5pt;text-align:center'), 'span' => 5],
        ], 54), 54);

        // B. Accounting entry (all empty)
        $put(Ab::row($col, [['h' => '<b>B.</b>&nbsp; <b>Accounting Entry:</b>', 'span' => 5, 'st' => 'font-size:7.5pt', 'pl' => 6, 'pt' => 3]], 14), 14);
        $put(Ab::row($col, [
            ['h' => 'Account Title', 'span' => 2, 'st' => 'text-align:center;font-size:7pt', 'pt' => 3],
            ['h' => 'UACS Code', 'st' => 'text-align:center;font-size:7pt', 'pt' => 3],
            ['h' => 'Debit', 'st' => 'text-align:center;font-size:7pt', 'pt' => 3],
            ['h' => 'Credit', 'st' => 'text-align:center;font-size:7pt', 'pt' => 3],
        ], 14), 14);
        $put(Ab::row($col, [['h' => '', 'span' => 2], ['h' => ''], ['h' => ''], ['h' => '']], 34), 34);

        // C. Certified (left) and D. Approved for payment (right)
        $left = Ab::d(6, 4, 120, null, '<b>C.</b>&nbsp; <b>Certified:</b>', 'font-size:7.5pt');
        foreach (['Cash Available', 'Subject to Authority to Debit Account (when applicable)', 'Supporting documents complete and amount claimed proper'] as $i => $text) {
            $left .= $this->box(40, 21 + $i * 13, false).Ab::d(52, 20 + $i * 13, $wLeft - 56, null, Html::e($text), 'font-size:7pt;white-space:nowrap');
        }
        $left .= $this->signatureLines(0, 66, $wLeft, $vm['accountant']['name'], $vm['accountant']['position'], (string) $vm['accountant_caption']);

        $right = Ab::d(6, 4, 160, null, '<b>D.</b>&nbsp; <b>Approved for Payment</b>', 'font-size:7.5pt');
        $words = $this->fonts->wrap((string) $vm['words'], $wRight - 20, Fonts::SANS, true, 7.5);
        if (count($words) > 4) {
            $words = array_slice($words, 0, 4);
            $warnings[] = 'The amount in words is longer than its box and was cut.';
        }
        $right .= Ab::d(10, 18, $wRight - 20, null, Html::lines($words, '', 9.5), 'font-size:7.5pt;font-weight:bold');
        $right .= $this->signatureLines(0, 66, $wRight, $vm['approver']['name'], $vm['approver']['position'], '');

        $put(Ab::row([$wLeft, $wRight], [['h' => $left], ['h' => $right]], 160), 160);

        // E. Receipt of payee and JEV No.
        $e = Ab::d(6, 4, 200, null, '<b>E.</b>&nbsp; <b>Receipt of Payee</b>', 'font-size:7.5pt');
        $e .= $this->fieldLine(6, 20, 'Check/ ADA No.:', 140).$this->fieldLine(160, 20, 'Date:', 90).$this->fieldLine(262, 20, 'Bank Name & Account Number:', 160, 108);
        $e .= $this->fieldLine(6, 38, 'Signature:', 140).$this->fieldLine(160, 38, 'Date:', 90).$this->fieldLine(262, 38, 'Printed Name:', 160, 50);
        $e .= $this->fieldLine(6, 58, 'Official Receipt No. & Date/Other Documents:', 420, 150);
        $jev = Ab::d(6, 4, 100, null, '<b>JEV No.</b>', 'font-size:7.5pt').Ab::line(6, 30, $col[4] - 18).Ab::d(6, 40, 40, null, 'Date', 'font-size:7pt').Ab::line(30, 50, $col[4] - 42);
        $put(Ab::row([$col[0] + $col[1] + $col[2] + $col[3], $col[4]], [['h' => $e], ['h' => $jev]], 82), 82);

        // Footer: form number, revision, effectivity
        $form = $vm['form'];
        $o .= Ab::d(0, $y + 6, $cw, null, '(Adopted from Goverment Accounting Manual : Appendix 32)', 'font-size:6.5pt;font-style:italic;white-space:nowrap')
            .Ab::d(0, $y + 17, $cw * 0.4, null, Html::e($form['no']), 'font-size:7pt;white-space:nowrap')
            .Ab::d($cw * 0.4, $y + 17, $cw * 0.2, null, Html::e('Rev. '.$form['revision']), 'font-size:7pt;text-align:center;white-space:nowrap')
            .Ab::d($cw * 0.6, $y + 17, $cw * 0.4, null, Html::e('Effectivity Date: '.$form['effectivity']), 'font-size:7pt;text-align:right;white-space:nowrap');

        if ($this->cut) {
            $warnings[] = 'Some text was longer than its box and was shortened with "...".';
        }

        return ['html' => Html::wrapDoc(PropertyFormParts::page($cw, $innerH, $o), $vm['title'], $this->fonts->fontFaceCss()), 'pages' => 1, 'warnings' => $warnings];
    }

    /** A small tick box; checked = an X inside. */
    private function box(float $x, float $y, bool $checked): string
    {
        return Ab::d($x, $y, 6, 6, $checked ? '<div style="text-align:center;font-size:7pt;line-height:6pt;font-weight:bold">X</div>' : '', 'border:0.6pt solid #000;');
    }

    /** Signature line, printed name, position and date, the way C and D show them. $y = top of the block. */
    private function signatureLines(float $x, float $y, float $w, string $name, string $position, string $caption): string
    {
        $o = Ab::d($x + 6, $y + 10, 50, null, 'Signature', 'font-size:7pt').Ab::line($x + 56, $y + 20, $w - 66);
        $o .= Ab::d($x + 6, $y + 28, 50, null, 'Printed Name', 'font-size:7pt')
            .Ab::d($x + 56, $y + 27, $w - 60, null, Html::e($this->fit($name, $w - 64, 8, true)), 'font-size:8pt;font-weight:bold;white-space:nowrap').Ab::line($x + 56, $y + 38, $w - 66);
        $o .= Ab::d($x + 6, $y + 46, 50, null, 'Position', 'font-size:7pt')
            .Ab::d($x + 56, $y + 45, $w - 60, null, Html::e($this->fit($position, $w - 64, 7.5)), 'font-size:7.5pt;white-space:nowrap').Ab::line($x + 56, $y + 56, $w - 66);

        if ($caption !== '') {
            $o .= Ab::d($x + 56, $y + 58, $w - 66, null, Html::e($caption), 'font-size:6pt;text-align:center;white-space:nowrap');
        }

        return $o.Ab::d($x + 6, $y + 72, 50, null, 'Date', 'font-size:7pt').Ab::line($x + 56, $y + 82, $w - 66);
    }

    /** "Label:" followed by a blank line. */
    private function fieldLine(float $x, float $y, string $label, float $w, float $labelW = 0): string
    {
        $lw = $labelW > 0 ? $labelW : $this->fonts->width($label, Fonts::SANS, false, 7.0) + 4;

        return Ab::d($x, $y, $lw, null, Html::e($label), 'font-size:7pt;white-space:nowrap').Ab::line($x + $lw, $y + 9, max(10.0, $w - $lw));
    }

    /** Shortens text with "..." when it is wider than the box. */
    private function fit(string $text, float $maxWidth, float $size, bool $bold = false): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');

        if ($text === '' || $this->fonts->width($text, Fonts::SANS, $bold, $size) <= $maxWidth) {
            return $text;
        }

        $this->cut = true;

        while ($text !== '' && $this->fonts->width($text.'...', Fonts::SANS, $bold, $size) > $maxWidth) {
            $text = mb_substr($text, 0, -1);
        }

        return rtrim($text).'...';
    }
}
