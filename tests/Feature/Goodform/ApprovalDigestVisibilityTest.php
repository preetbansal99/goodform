<?php

declare(strict_types=1);

use App\Support\PostApproval;

it('ensures PostApprovalActions.vue renders every digested composition field and fallback meta keys', function () {
    $contract = PostApproval::digestedFields();
    $vuePath = resource_path('js/components/publish/PostApprovalActions.vue');
    $vueSource = file_get_contents($vuePath);

    expect($vueSource)->toBeString()
        ->and($contract['composition'])->toContain('content', 'platform', 'social_account_id', 'content_type', 'meta', 'media')
        ->and($vueSource)->toContain('review.post.social_account?.display_label')
        ->and($vueSource)->toContain('reviewPlatform')
        ->and($vueSource)->toContain('reviewFormat')
        ->and($vueSource)->toContain('PostDetailsMedia')
        ->and($vueSource)->toContain('Object.entries(meta)')
        ->and($vueSource)->toContain('key: `meta:${key}`');
});
