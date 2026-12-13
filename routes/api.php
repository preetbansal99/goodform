<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AgentNative\A2aController;
use App\Http\Controllers\Api\AgentNative\ActionController as AgentNativeActionController;
use App\Http\Controllers\Api\AgentNative\ApplicationStateController as AgentNativeStateController;
use App\Http\Controllers\Api\AgentNative\SkillController as AgentNativeSkillController;
use App\Http\Controllers\Api\AgentNative\TeamDelegationController as AgentNativeTeamController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\ApiKeyController;
use App\Http\Controllers\Api\ChannelInsightsController;
use App\Http\Controllers\Api\ChannelPostingScheduleController;
use App\Http\Controllers\Api\ChannelQueueController;
use App\Http\Controllers\Api\DiscordController;
use App\Http\Controllers\Api\Goodform\AgentRunController as GoodformAgentRunController;
use App\Http\Controllers\Api\Goodform\AnalyticsDiagnosticsController as GoodformAnalyticsDiagnosticsController;
use App\Http\Controllers\Api\Goodform\AudienceController as GoodformAudienceController;
use App\Http\Controllers\Api\Goodform\AutoPlugController as GoodformAutoPlugController;
use App\Http\Controllers\Api\Goodform\BrainController as GoodformBrainController;
use App\Http\Controllers\Api\Goodform\BrandProfileController as GoodformBrandProfileController;
use App\Http\Controllers\Api\Goodform\BrandProfileExtractController as GoodformBrandProfileExtractController;
use App\Http\Controllers\Api\Goodform\CarouselController as GoodformCarouselController;
use App\Http\Controllers\Api\Goodform\CarouselTemplateController as GoodformCarouselTemplateController;
use App\Http\Controllers\Api\Goodform\CreatorToolsController as GoodformCreatorToolsController;
use App\Http\Controllers\Api\Goodform\ExternalReviewController as GoodformExternalReviewController;
use App\Http\Controllers\Api\Goodform\InboxController as GoodformInboxController;
use App\Http\Controllers\Api\Goodform\LearningController as GoodformLearningController;
use App\Http\Controllers\Api\Goodform\OAuthHealthController as GoodformOAuthHealthController;
use App\Http\Controllers\Api\Goodform\OutOfBandApprovalController as GoodformOutOfBandApprovalController;
use App\Http\Controllers\Api\Goodform\PlatformOptionsController as GoodformPlatformOptionsController;
use App\Http\Controllers\Api\Goodform\RecipeController as GoodformRecipeController;
use App\Http\Controllers\Api\Goodform\ReviewRequestController as GoodformReviewRequestController;
use App\Http\Controllers\Api\Goodform\ShareableReportController as GoodformShareableReportController;
use App\Http\Controllers\Api\Goodform\TrendController as GoodformTrendController;
use App\Http\Controllers\Api\IdeaController;
use App\Http\Controllers\Api\IdeaStageController;
use App\Http\Controllers\Api\InstagramAudioController;
use App\Http\Controllers\Api\LabelController;
use App\Http\Controllers\Api\PinterestBoardController;
use App\Http\Controllers\Api\PlatformController;
use App\Http\Controllers\Api\PostApprovalController;
use App\Http\Controllers\Api\PostController;
use App\Http\Controllers\Api\PostNoteController;
use App\Http\Controllers\Api\PostNoteMentionableController;
use App\Http\Controllers\Api\PostNoteReactionController;
use App\Http\Controllers\Api\PostRecurrenceController;
use App\Http\Controllers\Api\RepurposeController;
use App\Http\Controllers\Api\SignatureController;
use App\Http\Controllers\Api\SocialAccountController;
use App\Http\Controllers\Api\TikTokCreatorInfoController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Api\WebhookController;
use App\Http\Controllers\Api\WorkspaceController;
use Illuminate\Support\Facades\Route;

Route::post('/uploads/{token}', [UploadController::class, 'store'])
    ->middleware(['signed', 'throttle:signed-uploads'])
    ->whereUuid('token')
    ->name('api.uploads.store');

// Public token/signature-gated Goodform endpoints
Route::prefix('v1/goodform')->middleware(['throttle:60,1'])->name('api.v1.goodform.public.')->group(function () {
    Route::get('/external-reviews/{token}', [GoodformExternalReviewController::class, 'show'])->name('external-reviews.show');
    Route::post('/external-reviews/{token}/decide', [GoodformExternalReviewController::class, 'decide'])->name('external-reviews.decide');
    Route::post('/out-of-band-approvals/callback', [GoodformOutOfBandApprovalController::class, 'callback'])->name('out-of-band-approvals.callback');
    Route::get('/reports/public/{token}', [GoodformShareableReportController::class, 'showPublic'])->name('reports.show');
    Route::get('/oauth-reauth/{token}', [GoodformOAuthHealthController::class, 'inspectReauthLink'])->name('oauth-reauth.inspect');
});

Route::middleware(['auth:api', 'workspace.token', 'throttle:api'])->group(function () {
    Route::get('/analytics', [AnalyticsController::class, 'index'])->name('api.analytics.index');
    Route::get('/analytics/publications/{publication}', [AnalyticsController::class, 'showPublication'])
        ->whereUuid('publication')
        ->name('api.analytics.publications.show');

    Route::post('/uploads', [UploadController::class, 'create'])->name('api.uploads.create');

    Route::get('/posts', [PostController::class, 'index'])->name('api.posts.index');
    Route::post('/posts/batch', [PostController::class, 'storeBatch'])->name('api.posts.batch.store');
    Route::post('/posts', [PostController::class, 'store'])->name('api.posts.store');
    Route::get('/posts/{post}', [PostController::class, 'show'])->name('api.posts.show');
    Route::put('/posts/{post}', [PostController::class, 'update'])->name('api.posts.update');
    Route::delete('/posts/{post}', [PostController::class, 'destroy'])->name('api.posts.destroy');
    Route::patch('/posts/{post}/recurrence', [PostRecurrenceController::class, 'update'])->name('api.posts.recurrence.update');
    Route::delete('/posts/{post}/recurrence', [PostRecurrenceController::class, 'destroy'])->name('api.posts.recurrence.destroy');
    Route::post('/posts/{post}/media', [PostController::class, 'storeMedia'])->name('api.posts.store-media');
    Route::post('/posts/{post}/media/from-upload', [PostController::class, 'attachMediaFromUpload'])->name('api.posts.attach-media-from-upload');
    Route::post('/posts/{post}/media/from-url', [PostController::class, 'attachMediaFromUrl'])->name('api.posts.attach-media-from-url');
    Route::get('/posts/{post}/metrics', [PostController::class, 'metrics'])->name('api.posts.metrics');
    Route::get('/posts/{post}/preview', [PostController::class, 'preview'])->name('api.posts.preview');
    Route::get('/posts/{post}/notes/mentionables', [PostNoteMentionableController::class, 'index'])->name('api.posts.notes.mentionables.index');
    Route::get('/posts/{post}/notes', [PostNoteController::class, 'index'])->name('api.posts.notes.index');
    Route::post('/posts/{post}/notes', [PostNoteController::class, 'store'])->name('api.posts.notes.store');
    Route::get('/posts/{post}/notes/{note}', [PostNoteController::class, 'show'])->name('api.posts.notes.show');
    Route::put('/posts/{post}/notes/{note}', [PostNoteController::class, 'update'])->name('api.posts.notes.update');
    Route::delete('/posts/{post}/notes/{note}', [PostNoteController::class, 'destroy'])->name('api.posts.notes.destroy');
    Route::put('/posts/{post}/notes/{note}/reactions', [PostNoteReactionController::class, 'update'])->name('api.posts.notes.reactions.update');
    Route::delete('/posts/{post}/notes/{note}/reactions', [PostNoteReactionController::class, 'destroy'])->name('api.posts.notes.reactions.destroy');
    Route::post('/posts/{post}/approve', [PostApprovalController::class, 'approve'])->name('api.posts.approve');
    Route::post('/posts/{post}/reject', [PostApprovalController::class, 'reject'])->name('api.posts.reject');

    Route::get('/content-types', [PlatformController::class, 'contentTypes'])->name('api.content-types');

    Route::get('/workspace', [WorkspaceController::class, 'show'])->name('api.workspace.show');

    Route::get('/signatures', [SignatureController::class, 'index'])->name('api.signatures.index');
    Route::post('/signatures', [SignatureController::class, 'store'])->name('api.signatures.store');
    Route::put('/signatures/{signature}', [SignatureController::class, 'update'])->name('api.signatures.update');
    Route::delete('/signatures/{signature}', [SignatureController::class, 'destroy'])->name('api.signatures.destroy');

    Route::get('/ideas', [IdeaController::class, 'index'])->name('api.ideas.index');
    Route::post('/ideas', [IdeaController::class, 'store'])->name('api.ideas.store');
    Route::delete('/ideas', [IdeaController::class, 'bulkDestroy'])->name('api.ideas.bulk-destroy');
    Route::get('/ideas/{idea}', [IdeaController::class, 'show'])->whereUuid('idea')->name('api.ideas.show');
    Route::put('/ideas/{idea}', [IdeaController::class, 'update'])->whereUuid('idea')->name('api.ideas.update');
    Route::delete('/ideas/{idea}', [IdeaController::class, 'destroy'])->whereUuid('idea')->name('api.ideas.destroy');
    Route::post('/ideas/{idea}/duplicate', [IdeaController::class, 'duplicate'])->whereUuid('idea')->name('api.ideas.duplicate');
    Route::put('/ideas/{idea}/move', [IdeaController::class, 'move'])->whereUuid('idea')->name('api.ideas.move');

    Route::get('/idea-stages', [IdeaStageController::class, 'index'])->name('api.idea-stages.index');
    Route::post('/idea-stages', [IdeaStageController::class, 'store'])->name('api.idea-stages.store');
    Route::put('/idea-stages/order', [IdeaStageController::class, 'reorder'])->name('api.idea-stages.reorder');
    Route::put('/idea-stages/{ideaStage}', [IdeaStageController::class, 'update'])->whereUuid('ideaStage')->name('api.idea-stages.update');
    Route::delete('/idea-stages/{ideaStage}', [IdeaStageController::class, 'destroy'])->whereUuid('ideaStage')->name('api.idea-stages.destroy');

    Route::get('/labels', [LabelController::class, 'index'])->name('api.labels.index');
    Route::post('/labels', [LabelController::class, 'store'])->name('api.labels.store');
    Route::put('/labels/{label}', [LabelController::class, 'update'])->name('api.labels.update');
    Route::delete('/labels/{label}', [LabelController::class, 'destroy'])->name('api.labels.destroy');

    Route::get('/social-accounts', [SocialAccountController::class, 'index'])->name('api.social-accounts.index');
    Route::get('/social-accounts/{account}/boards', [PinterestBoardController::class, 'index'])
        ->middleware('throttle:60,1')
        ->name('api.social-accounts.boards');
    Route::post('/social-accounts/{account}/boards', [PinterestBoardController::class, 'store'])
        ->middleware('throttle:60,1')
        ->name('api.social-accounts.boards.store');
    Route::get('/social-accounts/{account}/tiktok-creator-info', [TikTokCreatorInfoController::class, 'show'])
        ->middleware('throttle:60,1')
        ->name('api.social-accounts.tiktok-creator-info');
    Route::get('/social-accounts/{account}/instagram-audio', [InstagramAudioController::class, 'index'])
        ->middleware('throttle:60,1')
        ->name('api.social-accounts.instagram-audio');
    Route::get('/social-accounts/{account}/instagram-audio/{audioId}', [InstagramAudioController::class, 'show'])
        ->whereNumber('audioId')
        ->middleware('throttle:60,1')
        ->name('api.social-accounts.instagram-audio.show');
    Route::get('/social-accounts/{account}/channels', [DiscordController::class, 'channels'])
        ->middleware('throttle:60,1')
        ->name('api.social-accounts.channels');

    Route::get('/channels/{account}/insights', [ChannelInsightsController::class, 'show'])
        ->whereUuid('account')
        ->name('api.channels.insights.show');
    Route::get('/channels/{account}/insights/publications', [ChannelInsightsController::class, 'publications'])
        ->whereUuid('account')
        ->name('api.channels.insights.publications');
    Route::get('/channels/{account}/posting-schedule', [ChannelPostingScheduleController::class, 'show'])
        ->whereUuid('account')
        ->name('api.channels.posting-schedule.show');
    Route::put('/channels/{account}/posting-schedule', [ChannelPostingScheduleController::class, 'update'])
        ->whereUuid('account')
        ->name('api.channels.posting-schedule.update');
    Route::post('/channels/{account}/posting-schedule/generate', [ChannelPostingScheduleController::class, 'generate'])
        ->whereUuid('account')
        ->name('api.channels.posting-schedule.generate');
    Route::post('/channels/{account}/posting-schedule/copy', [ChannelPostingScheduleController::class, 'copy'])
        ->whereUuid('account')
        ->name('api.channels.posting-schedule.copy');
    Route::get('/channels/{account}/queue/slots', [ChannelQueueController::class, 'slots'])
        ->whereUuid('account')
        ->name('api.channels.queue.slots');
    Route::put('/channels/{account}/queue/order', [ChannelQueueController::class, 'reorder'])
        ->whereUuid('account')
        ->name('api.channels.queue.order');
    Route::put('/channels/{account}/queue/slot', [ChannelQueueController::class, 'moveToSlot'])
        ->whereUuid('account')
        ->name('api.channels.queue.slot');

    Route::get('/repurpose-source-formats', [RepurposeController::class, 'sourceFormats'])->name('api.repurpose-source-formats.index');
    Route::get('/repurposes', [RepurposeController::class, 'index'])->name('api.repurposes.index');
    Route::post('/repurposes', [RepurposeController::class, 'store'])->name('api.repurposes.store');
    Route::get('/repurposes/{repurpose}', [RepurposeController::class, 'show'])->name('api.repurposes.show');
    Route::put('/repurposes/{repurpose}', [RepurposeController::class, 'update'])->name('api.repurposes.update');
    Route::get('/repurposes/{repurpose}/items', [RepurposeController::class, 'items'])->name('api.repurposes.items');
    Route::post('/repurposes/{repurpose}/activate', [RepurposeController::class, 'activate'])->name('api.repurposes.activate');
    Route::post('/repurposes/{repurpose}/pause', [RepurposeController::class, 'pause'])->name('api.repurposes.pause');
    Route::post('/repurposes/{repurpose}/resume', [RepurposeController::class, 'resume'])->name('api.repurposes.resume');
    Route::post('/repurposes/{repurpose}/disable', [RepurposeController::class, 'disable'])->name('api.repurposes.disable');
    Route::delete('/repurposes/{repurpose}', [RepurposeController::class, 'destroy'])->name('api.repurposes.destroy');

    Route::get('/webhooks', [WebhookController::class, 'index'])->name('api.webhooks.index');
    Route::post('/webhooks', [WebhookController::class, 'store'])->name('api.webhooks.store');
    Route::get('/webhooks/{webhook}', [WebhookController::class, 'show'])->name('api.webhooks.show');
    Route::put('/webhooks/{webhook}', [WebhookController::class, 'update'])->name('api.webhooks.update');
    Route::post('/webhooks/{webhook}/send-test', [WebhookController::class, 'sendTest'])->name('api.webhooks.send-test');
    Route::post('/webhooks/{webhook}/rotate-secret', [WebhookController::class, 'rotateSecret'])->name('api.webhooks.rotate-secret');
    Route::get('/webhooks/{webhook}/logs', [WebhookController::class, 'logs'])->name('api.webhooks.logs');
    Route::post('/webhooks/{webhook}/logs/{webhookLog}/replay', [WebhookController::class, 'replay'])->name('api.webhooks.replay');
    Route::delete('/webhooks/{webhook}', [WebhookController::class, 'destroy'])->name('api.webhooks.destroy');

    Route::get('/api-keys', [ApiKeyController::class, 'index'])->name('api.api-keys.index');
    Route::post('/api-keys', [ApiKeyController::class, 'store'])->name('api.api-keys.store');
    Route::delete('/api-keys/{apiToken}', [ApiKeyController::class, 'destroy'])->name('api.api-keys.destroy');

    Route::prefix('v1/goodform')->name('api.v1.goodform.')->group(function () {
        Route::get('/brand-profile', [GoodformBrandProfileController::class, 'show'])->name('brand-profile.show');
        Route::put('/brand-profile', [GoodformBrandProfileController::class, 'update'])->name('brand-profile.update');
        Route::delete('/brand-profile', [GoodformBrandProfileController::class, 'destroy'])->name('brand-profile.destroy');

        Route::get('/trends', [GoodformTrendController::class, 'index'])->name('trends.index');
        Route::post('/trends/refresh', [GoodformTrendController::class, 'refresh'])->name('trends.refresh');

        Route::get('/learning/experiments', [GoodformLearningController::class, 'index'])->name('learning.experiments.index');
        Route::post('/learning/experiments', [GoodformLearningController::class, 'store'])->name('learning.experiments.store');

        Route::get('/audience', [GoodformAudienceController::class, 'index'])->name('audience.index');

        Route::post('/brain/prepare', [GoodformBrainController::class, 'prepare'])->name('brain.prepare');

        Route::post('/posts/{post}/request-review', [GoodformReviewRequestController::class, 'store'])->name('posts.request-review');

        Route::get('/agent-runs', [GoodformAgentRunController::class, 'index'])->name('agent-runs.index');
        Route::post('/agent-runs', [GoodformAgentRunController::class, 'store'])->name('agent-runs.store');
        Route::get('/agent-runs/{agentRun}', [GoodformAgentRunController::class, 'show'])->whereUuid('agentRun')->name('agent-runs.show');
        Route::get('/agent-runs/{agentRun}/events', [GoodformAgentRunController::class, 'events'])->whereUuid('agentRun')->name('agent-runs.events');
        Route::post('/agent-runs/{agentRun}/cancel', [GoodformAgentRunController::class, 'cancel'])->whereUuid('agentRun')->name('agent-runs.cancel');
        Route::post('/agent-runs/{agentRun}/consent', [GoodformAgentRunController::class, 'consent'])->whereUuid('agentRun')->name('agent-runs.consent');

        // M1: Scheduled First Comments & Milestone Auto-Plugs
        Route::get('/posts/{post}/auto-plugs', [GoodformAutoPlugController::class, 'index'])->whereUuid('post')->name('auto-plugs.index');
        Route::post('/posts/{post}/auto-plugs', [GoodformAutoPlugController::class, 'store'])->whereUuid('post')->name('auto-plugs.store');
        Route::post('/posts/{post}/auto-plugs/evaluate', [GoodformAutoPlugController::class, 'evaluate'])->whereUuid('post')->name('auto-plugs.evaluate');

        // M2: 60-Second URL/Handle Brand Profile Auto-Extractor
        Route::post('/brand-profile/extract', [GoodformBrandProfileExtractController::class, 'store'])->name('brand-profile.extract');

        // M3: Digest-Bound Passwordless External Client Approval Links & Multi-Stage Chains
        Route::post('/posts/{post}/approval-stages', [GoodformExternalReviewController::class, 'addStage'])->whereUuid('post')->name('approval-stages.store');
        Route::post('/posts/{post}/external-reviews', [GoodformExternalReviewController::class, 'issue'])->whereUuid('post')->name('external-reviews.issue');

        // M4: Unified Social Inbox & Comment-to-DM Automation
        Route::get('/inbox', [GoodformInboxController::class, 'index'])->name('inbox.index');
        Route::post('/inbox/dm-rules', [GoodformInboxController::class, 'storeRule'])->name('inbox.dm-rules.store');
        Route::put('/inbox/rules/{rule}/approval', [GoodformInboxController::class, 'updateRuleApproval'])->whereUuid('rule')->name('inbox.dm-rules.approval');
        Route::post('/inbox/evaluate-inbound', [GoodformInboxController::class, 'evaluateInbound'])->name('inbox.evaluate-inbound');
        Route::post('/inbox/conversations/{conversation}/reply', [GoodformInboxController::class, 'sendReply'])->whereUuid('conversation')->name('inbox.conversations.reply');

        // M5: Out-of-Band 1-Click Approval Bots (Slack/Telegram/WhatsApp)
        Route::post('/posts/{post}/out-of-band-approvals', [GoodformOutOfBandApprovalController::class, 'dispatch'])->whereUuid('post')->name('out-of-band-approvals.dispatch');

        // M6: Native Brand-Kit Carousel & LinkedIn PDF Deck Generator
        Route::post('/carousels/generate', [GoodformCarouselController::class, 'generate'])->name('carousels.generate');
        Route::post('/carousels/images', [GoodformCarouselController::class, 'generateImages'])->name('carousels.images');
        Route::post('/carousels/render-html', [GoodformCarouselController::class, 'renderHtml'])->name('carousels.render-html');
        Route::post('/carousels/export-pdf', [GoodformCarouselController::class, 'exportPdf'])->name('carousels.export-pdf');
        Route::get('/carousel-templates', [GoodformCarouselTemplateController::class, 'index'])->name('carousel-templates.index');
        Route::post('/carousel-templates', [GoodformCarouselTemplateController::class, 'store'])->name('carousel-templates.store');
        Route::get('/carousel-templates/{template}/image', [GoodformCarouselTemplateController::class, 'image'])->whereUuid('template')->name('carousel-templates.image');
        Route::delete('/carousel-templates/{template}', [GoodformCarouselTemplateController::class, 'destroy'])->whereUuid('template')->name('carousel-templates.destroy');

        // M7: 2026 Platform-Native Publishing Parity & Instagram 3:4 Grid
        Route::post('/platform-options/validate', [GoodformPlatformOptionsController::class, 'validateOptions'])->name('platform-options.validate');
        Route::get('/instagram-grid', [GoodformPlatformOptionsController::class, 'instagramGrid'])->name('instagram-grid.index');

        // M8: Event-Driven Agentic Recipes
        Route::get('/recipes', [GoodformRecipeController::class, 'index'])->name('recipes.index');
        Route::post('/recipes', [GoodformRecipeController::class, 'store'])->name('recipes.store');
        Route::post('/recipes/{recipe}/trigger', [GoodformRecipeController::class, 'trigger'])->whereUuid('recipe')->name('recipes.trigger');

        // M9: Competitor Watchlist, Hook-vs-Hold & Best-Time Heatmap
        Route::get('/analytics/heatmap', [GoodformAnalyticsDiagnosticsController::class, 'heatmap'])->name('analytics.heatmap');
        Route::post('/analytics/hook-vs-hold', [GoodformAnalyticsDiagnosticsController::class, 'hookVsHold'])->name('analytics.hook-vs-hold');
        Route::get('/analytics/competitors', [GoodformAnalyticsDiagnosticsController::class, 'competitors'])->name('analytics.competitors.index');
        Route::post('/analytics/competitors', [GoodformAnalyticsDiagnosticsController::class, 'storeCompetitor'])->name('analytics.competitors.store');

        // M10: UTM Auto-Tagger, Learning Cohorts & Shareable Live Reports
        Route::post('/reports', [GoodformShareableReportController::class, 'store'])->name('reports.store');
        Route::post('/utm/tag', [GoodformShareableReportController::class, 'tagUtm'])->name('utm.tag');
        Route::post('/learning/cohorts/evaluate', [GoodformShareableReportController::class, 'evaluateCohort'])->name('learning.cohorts.evaluate');

        // M11: OAuth Health Watchdog & 1-Click Re-Auth Links
        Route::get('/oauth-health', [GoodformOAuthHealthController::class, 'status'])->name('oauth-health.status');
        Route::post('/social-accounts/{account}/reauth-links', [GoodformOAuthHealthController::class, 'issueReauthLink'])->whereUuid('account')->name('oauth-health.reauth-links.issue');

        // M12: Creator Habit & Capture UX Pack
        Route::get('/creator/streak', [GoodformCreatorToolsController::class, 'streak'])->name('creator.streak');
        Route::post('/creator/bulk-csv', [GoodformCreatorToolsController::class, 'importCsv'])->name('creator.bulk-csv');
        Route::post('/creator/quick-capture', [GoodformCreatorToolsController::class, 'quickCapture'])->name('creator.quick-capture');
        Route::post('/creator/learn-from-diff', [GoodformCreatorToolsController::class, 'learnFromDiff'])->name('creator.learn-from-diff');
    });

    Route::prefix('v1/agent-native')->name('api.v1.agent-native.')->group(function () {
        Route::get('/actions', [AgentNativeActionController::class, 'index'])->name('actions.index');
        Route::post('/actions/{action}', [AgentNativeActionController::class, 'invoke'])->name('actions.invoke');

        Route::get('/state', [AgentNativeStateController::class, 'index'])->name('state.index');
        Route::put('/state/{key}', [AgentNativeStateController::class, 'update'])->name('state.update');
        Route::delete('/state/{key}', [AgentNativeStateController::class, 'destroy'])->name('state.destroy');

        Route::get('/skills', [AgentNativeSkillController::class, 'index'])->name('skills.index');
        Route::get('/skills/{skill}', [AgentNativeSkillController::class, 'show'])->name('skills.show');

        Route::get('/team/specialists', [AgentNativeTeamController::class, 'specialists'])->name('team.specialists');
        Route::post('/team/delegate', [AgentNativeTeamController::class, 'delegate'])->name('team.delegate');
    });

    Route::post('/v1/a2a', [A2aController::class, 'rpc'])->name('api.v1.a2a.rpc');
});
