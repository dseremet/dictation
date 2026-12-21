<?php

namespace Ditactic\Dictation\Tests\Unit;

use Ditactic\Dictation\Support\TranscriptJoiner;
use PHPUnit\Framework\TestCase;

class TranscriptJoinerTest extends TestCase
{
    public function test_lowercases_a_part_that_continues_a_sentence(): void
    {
        $this->assertSame('Bol u desnom hipohondriju traje tri dana.', TranscriptJoiner::join(['Bol u desnom', 'Hipohondriju traje tri dana.']));
    }

    public function test_keeps_capitals_after_a_sentence_end(): void
    {
        foreach (['.', '!', '?', ':'] as $mark) {
            $this->assertSame("Prvo{$mark} Drugo.", TranscriptJoiner::join(["Prvo{$mark}", 'Drugo.']));
        }
    }

    public function test_keeps_a_line_break_at_the_end_of_a_part(): void
    {
        $this->assertSame("Anamneza\nStatus uredan.", TranscriptJoiner::join(["Anamneza\n", 'Status uredan.']));
    }

    public function test_keeps_all_caps_words(): void
    {
        $this->assertSame('Uraditi EKG sutra.', TranscriptJoiner::join(['Uraditi', 'EKG sutra.']));
    }

    public function test_single_capital_letter_is_lowercased(): void
    {
        $this->assertSame('Bol je u lijevoj ruci.', TranscriptJoiner::join(['Bol je', 'U lijevoj ruci.']));
    }

    public function test_skips_empty_parts(): void
    {
        $this->assertSame('Jedan. Dva.', TranscriptJoiner::join(['Jedan.', '  ', '', 'Dva.']));
        $this->assertSame('', TranscriptJoiner::join(['', ' ']));
    }

    public function test_without_case_fix_only_joins(): void
    {
        $this->assertSame('bol u desnom Hipohondriju', TranscriptJoiner::join(['bol u desnom', 'Hipohondriju'], false));
    }
}
