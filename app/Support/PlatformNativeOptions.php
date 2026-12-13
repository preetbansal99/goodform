<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Validation\ValidationException;

final class PlatformNativeOptions
{
    /**
     * Validate and normalize 2026 platform-native publishing options.
     *
     * @param  array<string, mixed>  $options
     * @return array{platform: string, normalized: array<string, mixed>, warnings: list<string>}
     */
    public static function validateAndNormalize(string $platform, array $options, string $content = ''): array
    {
        $platform = strtolower(trim($platform));
        $warnings = [];
        $normalized = [];

        switch ($platform) {
            case 'instagram':
                $trialReel = (bool) ($options['trial_reel'] ?? false);
                $collaborators = array_values(array_filter(array_map(
                    static fn (mixed $handle): string => ltrim(trim((string) $handle), '@'),
                    (array) ($options['collaborators'] ?? []),
                )));
                if (count($collaborators) > 3) {
                    throw ValidationException::withMessages(['collaborators' => 'Instagram allows at most 3 collaborators per post.']);
                }
                $normalized = [
                    'trial_reel' => $trialReel,
                    'collaborators' => $collaborators,
                    'cover_frame_ms' => max(0, (int) ($options['cover_frame_ms'] ?? 0)),
                    'grid_aspect_ratio' => '3:4',
                ];
                break;

            case 'tiktok':
                $photoMode = (bool) ($options['photo_mode'] ?? false);
                $photoCount = (int) ($options['photo_count'] ?? 0);
                if ($photoMode && ($photoCount < 2 || $photoCount > 35)) {
                    throw ValidationException::withMessages(['photo_count' => 'TikTok Photo Mode requires between 2 and 35 images.']);
                }
                $normalized = [
                    'photo_mode' => $photoMode,
                    'photo_count' => $photoCount,
                    'disable_duet' => (bool) ($options['disable_duet'] ?? false),
                    'disable_stitch' => (bool) ($options['disable_stitch'] ?? false),
                ];
                break;

            case 'linkedin':
                $pollOptions = array_values(array_filter(array_map(
                    static fn (mixed $item): string => trim((string) $item),
                    (array) ($options['poll_options'] ?? []),
                )));
                if ($pollOptions !== [] && (count($pollOptions) < 2 || count($pollOptions) > 4)) {
                    throw ValidationException::withMessages(['poll_options' => 'LinkedIn polls require 2 to 4 options.']);
                }
                $normalized = [
                    'pdf_document_title' => isset($options['pdf_document_title']) ? trim((string) $options['pdf_document_title']) : null,
                    'poll_options' => $pollOptions,
                    'poll_duration_days' => in_array((int) ($options['poll_duration_days'] ?? 7), [1, 3, 7, 14], true)
                        ? (int) ($options['poll_duration_days'] ?? 7)
                        : 7,
                ];
                break;

            case 'threads':
                $pollOptions = array_values(array_filter(array_map(
                    static fn (mixed $item): string => trim((string) $item),
                    (array) ($options['poll_options'] ?? []),
                )));
                if ($pollOptions !== [] && (count($pollOptions) < 2 || count($pollOptions) > 4)) {
                    throw ValidationException::withMessages(['poll_options' => 'Threads polls require 2 to 4 options.']);
                }
                $normalized = [
                    'topic_tag' => isset($options['topic_tag']) ? trim((string) $options['topic_tag']) : null,
                    'quote_post_id' => isset($options['quote_post_id']) ? trim((string) $options['quote_post_id']) : null,
                    'ghost_post_24h' => (bool) ($options['ghost_post_24h'] ?? false),
                    'poll_options' => $pollOptions,
                ];
                break;

            case 'bluesky':
                $threadgate = (string) ($options['threadgate'] ?? 'everyone');
                if (! in_array($threadgate, ['everyone', 'following', 'mentioned', 'nobody'], true)) {
                    throw ValidationException::withMessages(['threadgate' => 'Invalid Bluesky threadgate mode.']);
                }
                $normalized = [
                    'threadgate' => $threadgate,
                    'disable_quoting' => (bool) ($options['disable_quoting'] ?? false),
                ];
                break;

            case 'x':
            case 'twitter':
                if (preg_match('#https?://[^\s]+#i', $content)) {
                    $warnings[] = 'External URL detected in X main body: consider moving it to a first comment / auto-plug to avoid link reach penalty and $0.200/post link surcharge.';
                }
                $normalized = [
                    'reply_settings' => in_array((string) ($options['reply_settings'] ?? 'everyone'), ['everyone', 'mentioned', 'following'], true)
                        ? (string) ($options['reply_settings'] ?? 'everyone')
                        : 'everyone',
                    'move_link_to_first_comment' => (bool) ($options['move_link_to_first_comment'] ?? false),
                ];
                break;

            default:
                $normalized = $options;
                break;
        }

        return [
            'platform' => $platform,
            'normalized' => $normalized,
            'warnings' => $warnings,
        ];
    }
}
