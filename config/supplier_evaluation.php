<?php

/*
| Supplier Performance Evaluation, form ZCMC-F-PROC-28B Rev 0 (decision 92). PROVISIONAL: the form's lines overlap or leave
| gaps, so the thresholds below are a reading of it, until the office (Ma'am Yara) confirms. Change them HERE only.
| `min` = the lowest share (percent) that earns the line; the first line that fits wins. A finalized evaluation keeps a copy
| of the criteria it used, so changing this file never rewrites an old one.
*/
return [
    'provisional' => true,

    'form' => ['no' => 'ZCMC-F-PROC-28B', 'revision' => '0', 'effective' => 'May 25, 2026'],

    'criteria' => [
        'quality' => [
            'title' => 'Quality',
            'measure' => 'delivered lines with no replacement request',
            'options' => [
                'a' => ['points' => 40, 'min' => 100, 'label' => '100% delivered goods/services within specifications/within the terms of contract'],
                'b' => ['points' => 35, 'min' => 80, 'label' => 'at least 80% within specifications/within the terms of contract'],
                'c' => ['points' => 25, 'min' => 70, 'label' => 'at least 70% within specifications/terms of contract'],
                'd' => ['points' => 15, 'min' => 0, 'label' => 'at least 30% out of specification/terms of contract'],
            ],
        ],
        'timeliness' => [
            'title' => 'Timeliness',
            'measure' => 'POs fully delivered by their due date',
            'options' => [
                'a' => ['points' => 35, 'min' => 100, 'label' => '100% on time delivery of goods/services'],
                'b' => ['points' => 30, 'min' => 70, 'label' => 'at least 70% on time delivery'],
                'c' => ['points' => 25, 'min' => 50, 'label' => 'at least 50% on time delivery'],
                'd' => ['points' => 15, 'min' => 0, 'label' => 'at least 30% instances of non-performance'],
                // Used only when NOTHING at all was delivered.
                'e' => ['points' => 0, 'min' => null, 'label' => '100% instances non-performance'],
            ],
        ],
        'service' => [
            'title' => 'Service',
            'measure' => null, // not recorded by the system: the evaluator chooses
            'options' => [
                'a' => ['points' => 25, 'min' => null, 'label' => 'Responds/services within 7 days after inquiry/request'],
                'b' => ['points' => 12, 'min' => null, 'label' => 'Responds/services within 14 days after inquiry/request'],
                'c' => ['points' => 7, 'min' => null, 'label' => 'Responds/services more than 14 days after inquiry/request'],
            ],
        ],
    ],

    // Lowest total for each rating; checked top down.
    'ratings' => ['Excellent' => 95, 'Very Satisfactory' => 81, 'Satisfactory' => 61, 'Unsatisfactory' => 0],
];
