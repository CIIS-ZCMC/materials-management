<?php

namespace App\Support\Print;

/**
 * Pieces shared by the PAR and the ICS (step 6.3): the page shell, the header with the two seals, one signature
 * block and the table rows. Everything is placed by us in pt (see Ab); nothing is left to the PDF engine.
 */
final class PropertyFormParts
{
    public const HEADER_H = 56.0;
    public const LEAD = 10.0;
    public const ROW_H = 16.0;
    public const HEAD_H = 28.0;

    /** One printed page: a fixed-size block, everything inside is absolutely placed. */
    public static function page(float $cw, float $innerH, string $inner): string
    {
        return '<div class="page" style="width:'.$cw.'pt;height:'.$innerH.'pt;padding:'.Paper::MARGIN_TOP.'pt '.Paper::MARGIN_X.'pt 0 '.Paper::MARGIN_X.'pt">'
            .'<div style="position:relative;width:'.$cw.'pt;height:'.$innerH.'pt">'.$inner.'</div></div>';
    }

    /** The four header lines between the ZCMC seal (left) and the DOH seal (right), then the title. */
    public static function header(float $cw, array $lines, string $title, string $assets): string
    {
        $x0 = ($cw - 390) / 2;

        return '<img src="'.$assets.'/zcmc.png" style="position:absolute;left:'.($x0 + 6).'pt;top:3pt;height:44pt">'
            .Ab::d($x0 + 50, 4, 290, 46, Html::lines($lines, '', 11.0), 'text-align:center;font-family:\'lib-serif\',serif;font-size:9.5pt;line-height:11pt')
            .'<img src="'.$assets.'/DOH-small.png" style="position:absolute;left:'.($x0 + 344).'pt;top:3pt;height:44pt">'
            .Ab::d(0, 62, $cw, 18, Html::e($title), 'text-align:center;font-family:\'lib-serif\',serif;font-weight:bold;font-size:12pt;line-height:18pt');
    }

    /** "Entity Name:" and "Fund Cluster:" lines, and the document number at the right. */
    public static function info(float $cw, string $entity, string $fund, string $numberLabel, string $number, float $y): string
    {
        return Ab::d(0, $y, 70, null, 'Entity Name:', 'font-size:8pt;white-space:nowrap')
            .Ab::d(66, $y, $cw - 66, null, Html::e($entity), 'font-size:8pt;font-weight:bold;white-space:nowrap')
            .Ab::d(0, $y + 16, 70, null, 'Fund Cluster:', 'font-size:8pt;white-space:nowrap')
            .Ab::d(66, $y + 16, 170, null, Html::e($fund), 'font-size:8pt;white-space:nowrap')
            .Ab::line(66, $y + 27, 170)
            .Ab::d($cw * 0.58, $y + 16, 60, null, Html::e($numberLabel), 'font-size:8pt;white-space:nowrap')
            .Ab::d($cw * 0.58 + 52, $y + 16, $cw * 0.42 - 52, null, Html::e($number), 'font-size:8.5pt;font-weight:bold;white-space:nowrap')
            .Ab::line($cw * 0.58 + 52, $y + 27, $cw * 0.42 - 52);
    }

    /**
     * A signature block of one column: the name sits on the signature line, the caption under it, then the
     * position and its caption. $y = top of the block; the name line is at $y + 46.
     */
    public static function sign(float $x, float $y, float $w, string $name, string $nameCaption, string $position, string $positionCaption): string
    {
        return Ab::d($x, $y + 33, $w, 11, Html::e($name), 'text-align:center;font-weight:bold;font-size:8pt;white-space:nowrap')
            .Ab::line($x + 6, $y + 46, $w - 12)
            .Ab::d($x, $y + 48, $w, 9, Html::e($nameCaption), 'text-align:center;font-size:6.5pt;white-space:nowrap')
            .Ab::d($x, $y + 66, $w, 11, Html::e($position), 'text-align:center;font-size:7.5pt;white-space:nowrap')
            .Ab::line($x + 6, $y + 77, $w - 12)
            .Ab::d($x, $y + 79, $w, 9, Html::e($positionCaption), 'text-align:center;font-size:6.5pt;white-space:nowrap');
    }

    /** A "Date" line with its caption, $y = the line. */
    public static function dateLine(float $x, float $y, float $w): string
    {
        return Ab::line($x + 6, $y, $w - 12).Ab::d($x, $y + 2, $w, 9, 'Date', 'text-align:center;font-size:6.5pt');
    }

    public static function footer(float $cw, float $y, string $text): string
    {
        return Ab::d(0, $y, $cw, null, '<i>'.Html::e($text).'</i>', 'font-size:6.5pt;white-space:nowrap');
    }

    /** An empty grid row of the item table. */
    public static function blankRow(array $w, float $h): string
    {
        return Ab::row($w, array_map(static fn () => ['h' => ''], $w), $h);
    }
}
