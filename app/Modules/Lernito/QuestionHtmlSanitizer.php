<?php

declare(strict_types=1);

namespace App\Modules\Lernito;

use HTMLPurifier;
use HTMLPurifier_Config;
use HTMLPurifier_Context;
use HTMLPurifier_URI;
use HTMLPurifier_URIFilter;

/**
 * Allowlist HTML sanitizer for Lernito question stems and choices.
 * Preserves rich formatting, tables, safe images, and math formulas while
 * stripping scripts, event handlers, active content, and unsafe URI schemes.
 */
final class QuestionHtmlSanitizer
{
    private static ?HTMLPurifier $purifier = null;

    public static function sanitizeHtml(?string $html): string
    {
        if ($html === null || $html === '') {
            return '';
        }

        return self::purifier()->purify($html);
    }

    /**
     * @param array<int|string, mixed>|null $choices
     * @return array<int|string, mixed>|null
     */
    public static function sanitizeChoices(?array $choices): ?array
    {
        if ($choices === null) {
            return null;
        }

        $sanitized = [];
        foreach ($choices as $key => $choice) {
            if (is_string($choice)) {
                $sanitized[$key] = self::sanitizeHtml($choice);
            } elseif (is_int($choice) || is_float($choice)) {
                $sanitized[$key] = (string) $choice;
            } else {
                $sanitized[$key] = '';
            }
        }

        return $sanitized;
    }

    /**
     * @param array<int, mixed>|null $subQuestions
     * @return array<int, mixed>|null
     */
    public static function sanitizeSubQuestions(?array $subQuestions): ?array
    {
        if ($subQuestions === null) {
            return null;
        }

        $sanitized = [];
        foreach ($subQuestions as $idx => $sub) {
            if (!is_array($sub)) {
                $sanitized[$idx] = $sub;
                continue;
            }

            if (isset($sub['question']) && is_string($sub['question'])) {
                $sub['question'] = self::sanitizeHtml($sub['question']);
            }
            if (isset($sub['choices']) && is_array($sub['choices'])) {
                $sub['choices'] = self::sanitizeChoices($sub['choices']);
            }
            if (isset($sub['answer']) && is_string($sub['answer'])) {
                $sub['answer'] = self::sanitizeHtml($sub['answer']);
            }

            $sanitized[$idx] = $sub;
        }

        return $sanitized;
    }

    private static function purifier(): HTMLPurifier
    {
        if (self::$purifier !== null) {
            return self::$purifier;
        }

        $config = HTMLPurifier_Config::createDefault();
        $config->set('Core.Encoding', 'UTF-8');
        $config->set('Cache.DefinitionImpl', null);
        $config->set('Attr.DefaultImageAlt', '');
        $config->set('HTML.DefinitionID', 'famo-lernito-question');
        $config->set('HTML.DefinitionRev', 1);
        $config->set('URI.AllowedSchemes', [
            'http' => true,
            'https' => true,
            'data' => true,
        ]);
        $config->set('HTML.ForbiddenElements', [
            'script',
            'style',
            'iframe',
            'object',
            'embed',
            'applet',
            'form',
            'input',
            'textarea',
            'select',
            'button',
            'meta',
            'link',
            'base',
            'svg',
        ]);

        // Restrict data: URIs strictly to embedded image tags (never links).
        $uriDef = $config->getURIDefinition();
        $uriDef->addFilter(new class extends HTMLPurifier_URIFilter {
            public $name = 'RestrictDataSchemeToImages';

            public function filter(&$uri, $config, $context)
            {
                if ($uri instanceof HTMLPurifier_URI && $uri->scheme === 'data') {
                    return $context instanceof HTMLPurifier_Context
                        && $context->exists('EmbeddedURI')
                        && $context->get('EmbeddedURI') === true;
                }

                return true;
            }
        }, $config);

        if ($def = $config->maybeGetRawHTMLDefinition()) {
            $def->addElement('math', 'Inline', 'Flow', 'Common', [
                'xmlns' => 'URI',
                'display' => 'Enum#block,inline',
                'dir' => 'Enum#ltr,rtl',
            ]);

            $mathFlowTags = [
                'mrow', 'mi', 'mn', 'mo', 'msup', 'msub', 'msubsup',
                'mfrac', 'msqrt', 'mroot', 'mtext', 'mspace',
                'munder', 'mover', 'munderover', 'mstyle',
                'menclose', 'mfenced', 'mpadded', 'mphantom',
            ];
            foreach ($mathFlowTags as $tag) {
                $def->addElement($tag, 'Inline', 'Flow', 'Common', [
                    'mathvariant' => 'CDATA',
                    'displaystyle' => 'Enum#true,false',
                    'linethickness' => 'CDATA',
                    'stretchy' => 'Enum#true,false',
                    'fence' => 'Enum#true,false',
                ]);
            }

            $def->addElement('mtable', 'Inline', 'Optional: mtr | Flow', 'Common', []);
            $def->addElement('mtr', 'Inline', 'Optional: mtd | Flow', 'Common', []);
            $def->addElement('mtd', 'Inline', 'Flow', 'Common', [
                'columnspan' => 'Number',
                'rowspan' => 'Number',
            ]);
        }

        self::$purifier = new HTMLPurifier($config);
        return self::$purifier;
    }
}
