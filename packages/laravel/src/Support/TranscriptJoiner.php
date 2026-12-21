<?php

namespace Ditactic\Dictation\Support;

class TranscriptJoiner
{
    public static function join(array $texts, bool $fixCase = true): string
    {
        $out = '';
        $breakBefore = false;

        foreach ($texts as $text) {
            $text = (string) $text;
            $piece = trim($text);

            if ($piece === '') {
                continue;
            }

            if ($out === '') {
                $out = $piece;
            } else {
                $sentenceEnded = $breakBefore || preg_match('/[.!?:]$/u', $out) === 1;
                if ($fixCase && ! $sentenceEnded) {
                    $piece = self::lowerFirst($piece);
                }
                $out .= ($breakBefore ? "\n" : ' ').$piece;
            }

            $breakBefore = preg_match('/\n\s*$/u', $text) === 1;
        }

        return $out;
    }

    private static function lowerFirst(string $piece): string
    {
        $word = preg_split('/[\s,.;:!?]+/u', $piece, 2)[0] ?? '';

        if (mb_strlen($word) > 1 && mb_strtoupper($word) === $word) {
            return $piece;
        }

        return mb_strtolower(mb_substr($piece, 0, 1)).mb_substr($piece, 1);
    }
}
