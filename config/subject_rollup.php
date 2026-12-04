<?php

declare(strict_types=1);

/**
 * Data-driven Cross-Field Subject Rollup configuration.
 *
 * Used by `App\Modules\Exams\SubjectRollupResolver` when generating or recalculating
 * `exam_session_topics` suggestions from a Lernito shelf based on `students.field`.
 *
 * How it works:
 *   - `field_aliases`: maps normalized substrings of `students.field` to a canonical field key.
 *   - `middle_school_grades`: grades belonging to متوسطه ۱ where high-school cross-field rollups never apply.
 *   - `fields.<key>`:
 *       - `target_group`: canonical `curriculum_nodes.group_label` for this student field.
 *       - `subject_id_overrides`: optional explicit `[source_subject_id => target_subject_id]` overrides.
 *       - `rollups`: explicit many-to-one lesson rollups (e.g. حسابان/هندسه/گسسته/آمار و احتمال -> ریاضی for تجربی).
 *           * `target_lesson`: canonical lesson name to look up under `target_group` in `curriculum_nodes`.
 *           * `target_aliases`: additional normalized lesson names that identify the native target lesson.
 *           * `source_lessons`: normalized lesson names (trailing book numbers 1/2/3 are stripped automatically).
 *           * `from_groups`: source `curriculum_nodes.group_label` values eligible for this rollup.
 *           * `allow_missing_group`: whether to match when Lernito metadata omitted `group_name` (safe for branch-exclusive names like حسابان/هندسه/گسسته).
 *       - `same_name_shared_lessons`: shared lessons with identical names across branches (e.g. فیزیک, شیمی, فارسی)
 *         mapped to the student's branch node of the same grade ONLY when a matching node exists in `target_group`.
 */
return [
    'field_aliases' => [
        'تجربی' => 'tajrobi',
        'ریاضی' => 'riyazi',
        'فیزیک' => 'riyazi',
        'انسانی' => 'ensani',
    ],

    'middle_school_grades' => ['هفتم', 'هشتم', 'نهم'],

    'fields' => [
        'tajrobi' => [
            'target_group'         => 'علوم تجربی',
            'subject_id_overrides' => [],
            'rollups'              => [
                [
                    'target_lesson'       => 'ریاضی',
                    'target_aliases'      => ['ریاضی', 'ریاضی تجربی'],
                    'source_lessons'      => [
                        'حسابان',
                        'هندسه',
                        'هندسه تحلیلی',
                        'ریاضیات گسسته',
                        'گسسته',
                        'آمار و احتمال',
                        'آمار واحتمال',
                    ],
                    'from_groups'         => ['ریاضی و فیزیک'],
                    'allow_missing_group' => true,
                ],
                [
                    'target_lesson'       => 'ریاضی',
                    'target_aliases'      => ['ریاضی', 'ریاضی تجربی'],
                    'source_lessons'      => ['ریاضی', 'ریاضی ریاضی'],
                    'from_groups'         => ['ریاضی و فیزیک'],
                    'allow_missing_group' => false,
                ],
            ],
            'same_name_shared_lessons' => [
                'from_groups' => ['ریاضی و فیزیک'],
                'lessons'     => [
                    'فیزیک',
                    'شیمی',
                    'فارسی',
                    'ادبیات فارسی',
                    'نگارش',
                    'عربی',
                    'عربی زبان قرآن',
                    'زبان انگلیسی',
                    'انگلیسی',
                    'دین و زندگی',
                    'زمین شناسی',
                    'هویت اجتماعی',
                    'سلامت و بهداشت',
                    'انسان و محیط زیست',
                ],
            ],
        ],

        'riyazi' => [
            'target_group'         => 'ریاضی و فیزیک',
            'subject_id_overrides' => [],
            // Grades 11 & 12 math courses (حسابان، هندسه، گسسته، آمار و احتمال) MUST stay separate.
            // Borrowed `ریاضی` from علوم تجربی merges ONLY in grade 10 (where ریاضی و فیزیک also has a `ریاضی` node),
            // and stays separate in grades 11 & 12 so the admin decides.
            'rollups'              => [],
            'same_name_shared_lessons' => [
                'from_groups' => ['علوم تجربی'],
                'lessons'     => [
                    'ریاضی',
                    'فیزیک',
                    'شیمی',
                    'فارسی',
                    'ادبیات فارسی',
                    'نگارش',
                    'عربی',
                    'عربی زبان قرآن',
                    'زبان انگلیسی',
                    'انگلیسی',
                    'دین و زندگی',
                    'هویت اجتماعی',
                    'سلامت و بهداشت',
                    'انسان و محیط زیست',
                ],
            ],
        ],

        'ensani' => [
            'target_group'             => 'علوم انسانی',
            'subject_id_overrides'     => [],
            'rollups'                  => [],
            'same_name_shared_lessons' => [
                'from_groups' => [],
                'lessons'     => [],
            ],
        ],
    ],
];
