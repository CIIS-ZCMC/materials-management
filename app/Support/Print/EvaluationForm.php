<?php

namespace App\Support\Print;

use App\Models\SupplierEvaluation;

/** ZCMC-F-PROC-28B as flowing HTML for dompdf (decision 92). */
final class EvaluationForm
{
    public static function html(SupplierEvaluation $e, string $images): string
    {
        $d = $e->details;
        $form = config('supplier_evaluation.form');
        $t = static fn (?string $text): string => Html::e((string) $text);
        $box = static fn (bool $on): string => $on ? '[X]' : '[&nbsp;&nbsp;]';
        $logo = static fn (string $file): string => '<img src="'.Html::e($images.'/'.$file).'" style="height:52px">';

        $rows = '';
        $n = 0;

        foreach ($e->criteria as $key => $criterion) {
            $rows .= '<tr><td colspan="4" class="group">'.(++$n).'. '.$t($criterion['title']).'</td></tr>';

            foreach ($criterion['options'] as $option => $line) {
                $chosen = ($d['choices'][$key] ?? null) === $option;
                $rows .= '<tr><td>'.$t($line['label']).'</td><td class="c">'.$line['points'].'%</td><td class="c"><b>'.($chosen ? $line['points'].'%' : '').'</b></td><td>'.($chosen ? $t($d['remarks'][$key] ?? '') : '').'</td></tr>';
            }
        }

        $period = $e->period_from->format('M j, Y').' to '.$e->period_to->format('M j, Y');

        return '<!doctype html><html><head><meta charset="utf-8"><style>@page{margin:34px 38px}body{font-family:Helvetica,sans-serif;font-size:9pt}
table{width:100%;border-collapse:collapse}td,th{border:1px solid #000;padding:4px 6px;vertical-align:top}.plain td{border:0}.c{text-align:center}.group{font-weight:bold;background:#dce9f6}th{background:#fdf0c8}</style></head><body>'
            .'<table class="plain"><tr><td style="width:25%">'.$logo('zcmc.png').' '.$logo('DOH-small.png').'</td><td class="c">Republic of the Philippines<br>Department of Health<br><b>ZAMBOANGA CITY MEDICAL CENTER</b></td><td style="width:27%;font-size:8pt">Form No: '.$t($form['no']).'<br>Revision No: '.$t($form['revision']).'<br>Effectivity Date: '.$t($form['effective']).'<br>'.($e->isFinal() ? '<b>'.$t($e->series_number).'</b>' : '<b>DRAFT</b>').'</td></tr></table>'
            .'<h3 class="c">SUPPLIER’S PERFORMANCE EVALUATION REPORT</h3>'
            .'<table><tr><td>Supplier’s Name:</td><td>'.$t($e->supplier->name).'</td><td>Contact Person:</td><td>'.$t($d['contact_person'] ?? '').'</td></tr>'
            .'<tr><td>Address of the Bidder:</td><td>'.$t($d['address'] ?? '').'</td><td>Evaluation Date:</td><td>'.$t($d['evaluation_date'] ?? '').'</td></tr>'
            .'<tr><td>Contact Number:</td><td>'.$t($d['contact_no'] ?? '').'</td><td>Period Covered:</td><td>'.$t($period).'</td></tr></table>'
            .'<p style="font-size:8pt">Excellent 95-100% &nbsp; Very Satisfactory 81-94% &nbsp; Satisfactory 61-80% &nbsp; Unsatisfactory 60% and below</p>'
            .'<table><tr><th>Criteria</th><th style="width:9%">Weight</th><th style="width:9%">Earned</th><th style="width:27%">Remarks</th></tr>'.$rows
            .'<tr><td colspan="2" style="text-align:right"><b>Total</b></td><td class="c"><b>'.($e->total() === null ? '' : $e->total().'%').'</b></td><td><b>'.$t($e->rating()).'</b></td></tr></table>'
            .'<p>Recommendations: &nbsp; '.$box((bool) ($d['improvement'] ?? false)).' Improvement &nbsp;&nbsp; '.$box((bool) ($d['blacklisting'] ?? false)).' Blacklisting</p>'
            .'<table class="plain"><tr><td style="width:50%">Evaluated By:<br><br><br><b>'.$t($d['evaluator_name'] ?? '').'</b><br>Signature over Printed Name<br><br>'.$t($d['designation'] ?? '').'<br>Designation<br><br>'.$t($d['department'] ?? '').'<br>Department/Section/Unit</td>'
            .'<td>Conforme:<br><br><br>______________________________<br>Signature over Printed Name of the Supplier’s<br>Authorized Representative<br><br>Date and Time: ______________</td></tr></table></body></html>';
    }
}
