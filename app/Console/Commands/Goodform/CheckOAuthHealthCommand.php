<?php

declare(strict_types=1);

namespace App\Console\Commands\Goodform;

use App\Enums\SocialAccount\Status as SocialAccountStatus;
use App\Models\SocialAccount;
use Illuminate\Console\Command;

final class CheckOAuthHealthCommand extends Command
{
    protected $signature = 'goodform:oauth-health
        {--hours=72 : Warn when tokens expire within this many hours}
        {--workspace= : Optional workspace UUID filter}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Scan connected social accounts for disconnected or expiring OAuth tokens (default <=72h).';

    public function handle(): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $threshold = now()->addHours($hours);
        $workspaceId = $this->option('workspace');

        $query = SocialAccount::query();
        if (is_string($workspaceId) && $workspaceId !== '') {
            $query->where('workspace_id', $workspaceId);
        }

        $accounts = $query->get();
        $atRisk = [];

        foreach ($accounts as $account) {
            $isDisconnected = $account->disconnected_at !== null
                || $account->status === SocialAccountStatus::Disconnected;
            $isExpiringSoon = $account->token_expires_at !== null
                && $account->token_expires_at->lte($threshold);

            if ($isDisconnected || $isExpiringSoon) {
                $atRisk[] = [
                    'social_account_id' => $account->id,
                    'workspace_id' => $account->workspace_id,
                    'platform' => $account->platform?->value,
                    'username' => $account->username,
                    'status' => $isDisconnected ? 'disconnected' : 'expiring_soon',
                    'token_expires_at' => $account->token_expires_at?->toIso8601String(),
                ];
            }
        }

        if ((bool) $this->option('json')) {
            $this->line(json_encode([
                'checked_count' => $accounts->count(),
                'at_risk_count' => count($atRisk),
                'threshold_hours' => $hours,
                'at_risk' => $atRisk,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        if ($atRisk === []) {
            $this->info("OAuth Health OK: {$accounts->count()} accounts checked, 0 expiring within {$hours}h.");

            return self::SUCCESS;
        }

        $this->table(
            ['Account ID', 'Platform', 'Username', 'Health', 'Expires At'],
            array_map(static fn (array $row): array => [
                $row['social_account_id'],
                (string) $row['platform'],
                (string) ($row['username'] ?? '-'),
                $row['status'],
                (string) ($row['token_expires_at'] ?? 'disconnected'),
            ], $atRisk),
        );

        return self::SUCCESS;
    }
}
