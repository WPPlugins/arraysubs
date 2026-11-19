<?php

namespace ArraySubs\Features\Modules\Support;

use ArraySubs\Supports\Documentation;

defined('ABSPATH') || exit;

/** Published translation pack metadata for the informational, English-only card. */
final class TranslationCatalogs
{
    /** Get the tracked translation-pack download URL. */
    public static function downloadUrl(): string
    {
        return Documentation::url('downloads/arraysubs-translations.zip');
    }

    // English locale catalogs are deliberately excluded. Names are not gettext strings.
    private const LANGUAGES = [
        'ar'    => 'Arabic',
        'bg_BG' => 'Bulgarian',
        'zh_CN' => 'Chinese (Simplified, China)',
        'zh_TW' => 'Chinese (Traditional, Taiwan)',
        'hr'    => 'Croatian',
        'cs_CZ' => 'Czech',
        'da_DK' => 'Danish',
        'nl_NL' => 'Dutch',
        'et'    => 'Estonian',
        'fi'    => 'Finnish',
        'fr_FR' => 'French (France)',
        'de_DE' => 'German',
        'el'    => 'Greek',
        'he_IL' => 'Hebrew',
        'hu_HU' => 'Hungarian',
        'id_ID' => 'Indonesian',
        'ga'    => 'Irish',
        'it_IT' => 'Italian',
        'lv'    => 'Latvian',
        'lt_LT' => 'Lithuanian',
        'mlt'   => 'Maltese',
        'pl_PL' => 'Polish',
        'pt_PT' => 'Portuguese (Portugal)',
        'ro_RO' => 'Romanian',
        'sk_SK' => 'Slovak',
        'sl_SI' => 'Slovenian',
        'es_ES' => 'Spanish (Spain)',
        'sv_SE' => 'Swedish',
        'th'    => 'Thai',
        'uk'    => 'Ukrainian',
    ];

    /** @return array<int, array{code: string, name: string}> */
    public static function languages(): array
    {
        $languages = [];
        foreach (self::LANGUAGES as $code => $name) {
            $languages[] = ['code' => $code, 'name' => $name];
        }

        return $languages;
    }

}
