<?php

namespace App\Libraries\Sentiment;

/**
 * Chooses which free-text field of a table to score. Pure logic, no database.
 */
class SentimentColumnPicker
{
    const TEXT_TYPES = ['text', 'mediumtext', 'longtext'];
    const PREFERRED  = '/^(text|letter_?text|body|message|content|comm(unication)?_?text|full_?text)$/i';

    /**
     * @param array $types column name => MySQL data type
     * @return string|null
     */
    public static function pick(array $types)
    {
        $candidates = [];
        foreach ($types as $name => $type) {
            if (in_array(strtolower($type), self::TEXT_TYPES, true) && strtolower($name) !== 'id') {
                $candidates[] = $name;
            }
        }
        if (!$candidates) {
            return null;
        }
        foreach ($candidates as $name) {
            if (preg_match(self::PREFERRED, $name)) {
                return $name;
            }
        }
        return $candidates[0];
    }

    /** Is this a name the scorer may read? (guards the --column option) */
    public static function valid(array $types, $column)
    {
        return isset($types[$column]) && in_array(strtolower($types[$column]), self::TEXT_TYPES, true);
    }
}
