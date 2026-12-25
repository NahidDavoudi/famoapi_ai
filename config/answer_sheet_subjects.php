<?php

declare(strict_types=1);

/**
 * Canonical lesson aliases used only by electronic answer-sheet grading.
 *
 * Keep the alias lists data-driven: adding a raw Lernito spelling must not
 * require adding another lesson-specific branch in AnswerSheetSubjectGrouper.
 * The math-family table is based on the audited Lernito/config/backfill labels;
 * ambiguous composite labels intentionally remain unmapped until reviewed.
 */
return [
    // Both students.field values and Lernito topic group labels are accepted.
    'field_aliases' => [
        'experimental' => ['تجربی', 'علوم تجربی'],
        'humanities'   => ['انسانی', 'علوم انسانی', 'ادبیات و علوم انسانی'],
        'math_physics' => ['ریاضی', 'ریاضی و فیزیک', 'فیزیک'],
    ],

    // Any recognized math-family lesson is rolled up only for these fields.
    // All other fields use the per-course canonical names below and are flagged.
    'field_math_targets' => [
        'experimental' => 'ریاضی',
        'humanities'   => 'ریاضی و آمار',
    ],

    // Canonical course => raw spellings/aliases. A math-physics student (or an
    // unknown field) keeps these canonical courses separate from one another.
    'math_family_aliases' => [
        'ریاضی' => [
            'ریاضی', 'ریاضیات', 'ریاضی تجربی', 'ریاضی ریاضی', 'ریاضی-2', 'ریاضی÷',
        ],
        'ریاضی و آمار' => [
            'ریاضی و آمار',
        ],
        'حسابان' => [
            'حسابان', 'حساب دیفرانسیل و انتگرال', 'دیفرانسیل',
        ],
        'هندسه' => [
            'هندسه', 'هندسه تحلیلی',
        ],
        'گسسته' => [
            'گسسته', 'ریاضیات گسسته',
        ],
        'آمار و احتمال' => [
            'آمار و احتمال', 'آمارواحتمال', 'آمار',
        ],
        'جبر' => [
            'جبر',
        ],
        'جبر و احتمال' => [
            'جبر و احتمال',
        ],
    ],

    // Unambiguous spelling/alias groups for non-math lessons. Multi-target or
    // composite legacy labels (for example «جامعه» and «علوم-زیست») are omitted
    // so they stay separate and carry the `unmapped` flag for operator review.
    'lesson_aliases' => [
        'زیست‌شناسی'      => ['زیست‌شناسی', 'زیست شناسی', 'زیست'],
        'شیمی'            => ['شیمی'],
        'فیزیک'           => ['فیزیک'],
        'ادبیات'          => ['ادبیات'],
        'ادبیات فارسی'    => ['ادبیات فارسی'],
        'فارسی'           => ['فارسی'],
        'نگارش'           => ['نگارش'],
        'علوم و فنون ادبی' => ['علوم و فنون ادبی', 'فنون', 'فنون ادبی', 'فنون و ادبیات فارسی'],
        'عربی'            => ['عربی', 'عربی زبان قرآن', 'عربی، زبان قرآن'],
        'زبان انگلیسی'    => ['زبان انگلیسی', 'انگلیسی', 'زبان خارجه', 'زبان'],
        'دین و زندگی'     => ['دین و زندگی', 'دینی', 'معارف اسلامی', 'تعلیمات دینی', 'قرآن و تعالیم دینی'],
        'تاریخ'           => ['تاریخ', 'تاریخ ایران و جهان', 'تاریخ معاصر', 'تاریخ معاصر ایران'],
        'جغرافیا'         => ['جغرافیا', 'جغرافیای ایران', 'جغرافیای عمومی'],
        'جامعه‌شناسی'     => ['جامعه‌شناسی', 'جامعه شناسی'],
        'روان‌شناسی'      => ['روان‌شناسی', 'روان شناسی', 'روانشناسی'],
        'فلسفه'           => ['فلسفه'],
        'فلسفه و منطق'    => ['فلسفه و منطق'],
        'منطق'            => ['منطق'],
        'مطالعات اجتماعی' => ['مطالعات اجتماعی', 'مطالعات'],
        'علوم اجتماعی'    => ['علوم اجتماعی'],
        'زمین‌شناسی'      => ['زمین‌شناسی', 'زمین شناسی'],
        'اقتصاد'          => ['اقتصاد'],
        'علوم'            => ['علوم'],
    ],

    // Cross-lesson visibility grants for backend access control.
    // A classroom mapped to any key lesson also receives full read/mark access
    // to every listed standard lesson (middle-school Science is fully visible
    // to Physics, Chemistry, and Biology instructors with no topic splitting).
    'shared_lesson_grants' => [
        'فیزیک'      => ['علوم'],
        'شیمی'       => ['علوم'],
        'زیست‌شناسی' => ['علوم'],
    ],

    'grade_words' => [
        'هفتم' => 'هفتم', '7' => 'هفتم',
        'هشتم' => 'هشتم', '8' => 'هشتم',
        'نهم' => 'نهم', '9' => 'نهم',
        'دهم' => 'دهم', '10' => 'دهم',
        'یازدهم' => 'یازدهم', '11' => 'یازدهم',
        'دوازدهم' => 'دوازدهم', '12' => 'دوازدهم', 'کنکور' => 'دوازدهم',
    ],

    // Legacy textbook numbers found in backfill_exam_results_curriculum.php.
    // The lesson-specific overrides are intentional (for example حسابان 1).
    'book_number_grade_map' => [
        '1' => 'دهم', '2' => 'یازدهم', '3' => 'دوازدهم',
    ],
    'book_number_grade_overrides' => [
        'حسابان' => ['1' => 'یازدهم', '2' => 'دوازدهم'],
        'فلسفه'  => ['1' => 'یازدهم', '2' => 'دوازدهم'],
    ],

    'chapter_max_length' => 255,
];
