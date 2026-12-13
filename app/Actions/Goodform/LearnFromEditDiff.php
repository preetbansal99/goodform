<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

final class LearnFromEditDiff
{
    /** @var list<string> */
    private const array AI_CLICHES = [
        'delve', 'tapestry', 'unlock', 'game-changer', 'leverage', 'synergy', 'in today\'s fast-paced',
    ];

    /**
     * Compare an AI-generated draft against a human-edited final version and propose Brand Profile voice rules.
     *
     * @return array{
     *   original_words: int,
     *   edited_words: int,
     *   length_delta_percent: float,
     *   proposed_rules: list<string>
     * }
     */
    public function analyze(string $aiDraft, string $humanFinal): array
    {
        $origWords = str_word_count($aiDraft);
        $editWords = str_word_count($humanFinal);
        $deltaPercent = $origWords > 0 ? round((($editWords - $origWords) / $origWords) * 100, 1) : 0.0;

        $rules = [];

        if ($deltaPercent <= -20.0) {
            $rules[] = 'Keep drafts tighter and cut intro/outro filler by ~25%.';
        } elseif ($deltaPercent >= 25.0) {
            $rules[] = 'Expand drafts with more concrete details and examples.';
        }

        if (str_contains($aiDraft, '—') && ! str_contains($humanFinal, '—')) {
            $rules[] = 'Avoid em-dashes; prefer crisp periods or commas.';
        }

        $origHashtags = preg_match_all('/#\w+/', $aiDraft);
        $editHashtags = preg_match_all('/#\w+/', $humanFinal);
        if ($origHashtags > 0 && $editHashtags === 0) {
            $rules[] = 'Do not append hashtags to posts.';
        }

        $removedCliches = [];
        $lowerOrig = strtolower($aiDraft);
        $lowerEdit = strtolower($humanFinal);
        foreach (self::AI_CLICHES as $cliche) {
            if (str_contains($lowerOrig, $cliche) && ! str_contains($lowerEdit, $cliche)) {
                $removedCliches[] = $cliche;
            }
        }
        if ($removedCliches !== []) {
            $rules[] = 'Ban generic AI phrasing: '.implode(', ', $removedCliches).'.';
        }

        if ($rules === []) {
            $rules[] = 'Preserve the author\'s direct, conversational cadence from this revision.';
        }

        return [
            'original_words' => $origWords,
            'edited_words' => $editWords,
            'length_delta_percent' => $deltaPercent,
            'proposed_rules' => $rules,
        ];
    }
}
