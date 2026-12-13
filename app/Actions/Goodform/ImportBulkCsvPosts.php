<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Enums\Post\Status as PostStatus;
use App\Enums\SocialAccount\Platform;
use App\Models\Post;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Validation\ValidationException;

final class ImportBulkCsvPosts
{
    public const int MAX_ROWS = 400;

    /**
     * Import up to 400 CSV rows strictly as Draft or PendingApproval (NEVER Scheduled/Publishing without human review).
     *
     * Expected header columns: content, platform (optional), status (optional: draft|pending_approval)
     *
     * @return array{imported_count: int, post_ids: list<string>, enforced_status: string}
     */
    public function handle(
        Workspace $workspace,
        User $actor,
        string $csvContent,
        string $defaultStatus = 'draft',
    ): array {
        $targetStatus = $defaultStatus === 'pending_approval'
            ? PostStatus::PendingApproval
            : PostStatus::Draft;

        $lines = preg_split("/\r\n|\n|\r/", trim($csvContent)) ?: [];
        if (count($lines) < 2) {
            throw ValidationException::withMessages(['csv' => 'CSV must include a header row and at least one post row.']);
        }

        $headers = array_map(static fn (string $h): string => strtolower(trim($h)), str_getcsv($lines[0], ',', '"', '\\'));
        $contentIdx = array_search('content', $headers, true);
        if ($contentIdx === false) {
            throw ValidationException::withMessages(['csv' => 'CSV header must include a "content" column.']);
        }
        $platformIdx = array_search('platform', $headers, true);

        $dataLines = array_slice($lines, 1);
        if (count($dataLines) > self::MAX_ROWS) {
            throw ValidationException::withMessages(['csv' => 'Bulk CSV import supports at most '.self::MAX_ROWS.' rows per batch.']);
        }

        $createdIds = [];
        foreach ($dataLines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $row = str_getcsv($line, ',', '"', '\\');
            $content = trim((string) ($row[$contentIdx] ?? ''));
            if ($content === '') {
                continue;
            }

            $platformValue = $platformIdx !== false ? strtolower(trim((string) ($row[$platformIdx] ?? ''))) : '';
            $platform = Platform::tryFrom($platformValue);

            $post = Post::create([
                'workspace_id' => $workspace->id,
                'user_id' => $actor->id,
                'content' => $content,
                'platform' => $platform,
                'status' => $targetStatus,
                'meta' => ['imported_via' => 'bulk_csv'],
            ]);

            $createdIds[] = $post->id;
        }

        return [
            'imported_count' => count($createdIds),
            'post_ids' => $createdIds,
            'enforced_status' => $targetStatus->value,
        ];
    }
}
