<?php

declare(strict_types=1);

use App\Enums\User\Locale;

test('chat support copy exists in every locale', function (string $locale) {
    expect(__('sidebar.support.chat', [], $locale))
        ->not->toBe('sidebar.support.chat')
        ->not->toBeEmpty();
})->with(Locale::values());

test('english chat support copy is chat support', function () {
    expect(__('sidebar.support.chat'))->toBe('Chat support');
});

test('community group copy exists in every locale', function (string $locale) {
    expect(__('sidebar.support.community', [], $locale))
        ->not->toBe('sidebar.support.community')
        ->not->toBeEmpty();
})->with(Locale::values());

test('english community group copy is community', function () {
    expect(__('sidebar.support.community'))->toBe('Community');
});

test('the support menu shows help center and changelog without crisp chat', function () {
    expect(file_get_contents(resource_path('js/components/WorkspaceMenuContent.vue')))
        ->toContain('sidebar-support-help-center')
        ->toContain('sidebar-support-changelog')
        ->not->toContain('openSupportChat');
});
