<?php

declare(strict_types=1);

namespace Tests\Modules\Lernito;

use App\Modules\Lernito\QuestionHtmlSanitizer;
use App\Modules\Lernito\QuestionNormalizer;
use PHPUnit\Framework\TestCase;

final class QuestionHtmlSanitizerTest extends TestCase
{
    private const TINY_PNG_DATA_URI = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    public function testSanitizerRemovesScriptsEventHandlersAndJavascriptUrlsWhileKeepingTablesImagesAndFormulas(): void
    {
        $dirtyHtml = '<p>متن سؤال با فرمول $\\frac{a}{b}$ و $x &lt; 5$ و $$\\int_0^1 x^2\\,dx$$</p>'
            . '<math xmlns="http://www.w3.org/1998/Math/MathML"><mfrac><mi>a</mi><mi>b</mi></mfrac></math>'
            . '<table><thead><tr><th>ستون ۱</th></tr></thead><tbody><tr><td colspan="2" rowspan="2">سلول جدول</td></tr></tbody></table>'
            . '<img src="https://api.lernito.com/lernito-public/question-images/abc" width="120" height="60" onerror="alert(1)" />'
            . '<img src="' . self::TINY_PNG_DATA_URI . '" onload="alert(2)" />'
            . '<img src="data:image/svg+xml,<svg onload=alert(3)>" />'
            . '<img src="javascript:alert(4)" />'
            . '<script>alert("xss")</script>'
            . '<div onclick="alert(5)" onmouseover="steal()">کلیک</div>'
            . '<a href="javascript:alert(6)">لینک بد</a>'
            . '<a href="  JaVaScRiPt:alert(7)">لینک مبهم</a>'
            . '<a href="https://famoacademy.ir">لینک امن</a>'
            . '<svg onload="alert(8)"><script>alert(9)</script></svg>'
            . '<iframe src="https://evil.example"></iframe>'
            . '<p style="text-align:left; background:url(javascript:alert(10))">استایل</p>'
            . '<math><mtext><table><mglyph><style><!--</style><img title="--&gt;&lt;img src=x onerror=alert(11)&gt;">';

        $clean = QuestionHtmlSanitizer::sanitizeHtml($dirtyHtml);

        // Safe content preserved
        self::assertStringContainsString('$\\frac{a}{b}$', $clean);
        self::assertStringContainsString('$$\\int_0^1 x^2\\,dx$$', $clean);
        self::assertStringContainsString('$x &lt; 5$', $clean);
        self::assertStringContainsString('<math xmlns="http://www.w3.org/1998/Math/MathML"><mfrac><mi>a</mi><mi>b</mi></mfrac></math>', $clean);
        self::assertStringContainsString('<table><thead><tr><th>ستون ۱</th></tr></thead><tbody><tr><td colspan="2" rowspan="2">سلول جدول</td></tr></tbody></table>', $clean);
        self::assertStringContainsString('https://api.lernito.com/lernito-public/question-images/abc', $clean);
        self::assertStringContainsString(self::TINY_PNG_DATA_URI, $clean);
        self::assertStringContainsString('<a href="https://famoacademy.ir">لینک امن</a>', $clean);
        self::assertStringContainsString('text-align:left', $clean);

        // Dangerous payloads removed
        self::assertStringNotContainsString('<script', $clean);
        self::assertStringNotContainsString('<svg', $clean);
        self::assertStringNotContainsString('<iframe', $clean);
        self::assertStringNotContainsString('onerror', $clean);
        self::assertStringNotContainsString('onload', $clean);
        self::assertStringNotContainsString('onclick', $clean);
        self::assertStringNotContainsString('onmouseover', $clean);
        self::assertStringNotContainsString('javascript:', strtolower($clean));
        self::assertStringNotContainsString('data:image/svg+xml', strtolower($clean));
    }

    public function testQuestionNormalizerSanitizesQuestionChoicesAndSubQuestions(): void
    {
        $normalized = QuestionNormalizer::normalizeQuestion([
            '_id' => '59a50a75ea14f12a398ac29d',
            'type' => 'multipart',
            'question' => '<p>سوال با جدول <table><tr><td>داده</td></tr></table></p><script>alert(1)</script>',
            'choices' => [
                '<span>$x^2 + 1$</span><img src=x onerror=alert(1)>',
                '<a href="javascript:alert(2)">گزینه ۲</a>',
            ],
            'subQuestions' => [
                [
                    'type' => 'multipleChoice',
                    'question' => '<p onclick="evil()">بخش اول $\\sqrt{2}$</p><iframe src="https://evil.test"></iframe>',
                    'choices' => [
                        '<table><tr><td>۱</td></tr></table><script>alert(3)</script>',
                        '<img src="https://api.lernito.com/c.png" onload="alert(4)" />',
                    ],
                ],
            ],
        ], 'motevasete1');

        $qRow = $normalized['question'];
        self::assertStringContainsString('<table><tr><td>داده</td></tr></table>', $qRow['question_html']);
        self::assertStringNotContainsString('<script', $qRow['question_html']);

        $choices = json_decode((string) $qRow['choices_json'], true);
        self::assertIsArray($choices);
        self::assertStringContainsString('$x^2 + 1$', $choices[0]);
        self::assertStringNotContainsString('onerror', $choices[0]);
        self::assertStringNotContainsString('javascript:', strtolower($choices[1]));

        $subQuestions = json_decode((string) $qRow['sub_questions_json'], true);
        self::assertIsArray($subQuestions);
        self::assertStringContainsString('$\\sqrt{2}$', $subQuestions[0]['question']);
        self::assertStringNotContainsString('onclick', $subQuestions[0]['question']);
        self::assertStringNotContainsString('<iframe', $subQuestions[0]['question']);
        self::assertStringContainsString('<table><tr><td>۱</td></tr></table>', $subQuestions[0]['choices'][0]);
        self::assertStringNotContainsString('<script', $subQuestions[0]['choices'][0]);
        self::assertStringContainsString('https://api.lernito.com/c.png', $subQuestions[0]['choices'][1]);
        self::assertStringNotContainsString('onload', $subQuestions[0]['choices'][1]);
    }
}
