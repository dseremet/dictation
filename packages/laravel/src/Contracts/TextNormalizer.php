<?php

namespace Ditactic\Dictation\Contracts;

use Ditactic\Dictation\Exceptions\TranscriptionException;

/**
 * Runs the engine's text normaliser (numbers to digits, spoken punctuation
 * commands, glossary, units) over plain texts, e.g. pieces of a transcript
 * that were cut up after transcription.
 */
interface TextNormalizer
{
    /**
     * @param  list<string>  $texts
     * @return list<string> Same order and length as `$texts`.
     *
     * @throws TranscriptionException when the engine fails.
     */
    public function normalizeTexts(array $texts, string $language): array;
}
