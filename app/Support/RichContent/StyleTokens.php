<?php

namespace App\Support\RichContent;

/** Tiny value grammar: CSS is never forwarded. Classes are regenerated from bounded tokens. */
final class StyleTokens
{
    public const VERSION = 'tokens-v2';

    /** @return list<string> */
    public static function classes(string $classes, string $style): array
    {
        $tokens = [];
        foreach (explode(' ', $classes) as $class) {
            if (preg_match('/^rc-(?:align-(?:start|end|left|right|center|justify)|color-[0-9a-f]{6}|bg-[0-9a-f]{6}|(?:width|height)-[1-9][0-9]{0,3}|lead|small|underline)$/D', $class)) {
                $tokens[explode('-', $class, 3)[1]] = $class;
            } elseif (in_array($class, ['lead', 'small'], true)) {
                $tokens[$class] = 'rc-'.$class;
            }
        }
        foreach (explode(';', $style) as $declaration) {
            $pair = explode(':', $declaration, 2);
            if (count($pair) !== 2) {
                continue;
            }
            [$property, $value] = array_map(trim(...), $pair);
            $value = strtolower($value);
            $property = strtolower($property);
            if ($property === 'text-align' && in_array($value, ['start', 'end', 'left', 'right', 'center', 'justify'], true)) {
                $tokens['align'] = 'rc-align-'.$value;
            } elseif (in_array($property, ['color', 'background-color'], true) && preg_match('/^#([0-9a-f]{6})$/D', $value, $match)) {
                $key = $property === 'color' ? 'color' : 'bg';
                $tokens[$key] = 'rc-'.$key.'-'.$match[1];
            } elseif (in_array($property, ['width', 'height'], true) && preg_match('/^([1-9][0-9]{0,3})px$/D', $value, $match)) {
                $tokens[$property] = 'rc-'.$property.'-'.$match[1];
            } elseif ($property === 'text-decoration' && $value === 'underline') {
                $tokens['underline'] = 'rc-underline';
            }
        }
        // Inline declarations override canonical token values, and the last valid declaration wins.
        $tokens = array_values($tokens);
        sort($tokens);

        return $tokens;
    }

    /** @param list<string> $tokens */
    public static function declarations(array $tokens): string
    {
        $declarations = [];
        foreach ($tokens as $token) {
            if (preg_match('/^rc-(color|bg)-([0-9a-f]{6})$/D', $token, $match)) {
                $declarations[] = ($match[1] === 'color' ? 'color' : 'background-color').':#'.$match[2];
            } elseif (preg_match('/^rc-align-(start|end|left|right|center|justify)$/D', $token, $match)) {
                $declarations[] = 'text-align:'.$match[1];
            } elseif (preg_match('/^rc-(width|height)-([1-9][0-9]{0,3})$/D', $token, $match)) {
                $declarations[] = $match[1].':'.$match[2].'px';
            } elseif ($token === 'rc-underline') {
                $declarations[] = 'text-decoration:underline';
            }
        }

        return implode(';', $declarations);
    }
}
