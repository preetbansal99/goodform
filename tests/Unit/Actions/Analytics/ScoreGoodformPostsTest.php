<?php

declare(strict_types=1);

use App\Actions\Analytics\ScoreGoodformPosts;

it('scores comparable connected posts by views and engagement percentiles', function () {
    $posts = [
        ['id' => 'one', 'platform' => 'instagram', 'format' => 'reel', 'observation_hours' => 24, 'views' => 100, 'reactions' => 10, 'comments' => 0, 'shares' => 0, 'excerpt' => null],
        ['id' => 'two', 'platform' => 'instagram', 'format' => 'reel', 'observation_hours' => 24, 'views' => 200, 'reactions' => 40, 'comments' => 0, 'shares' => 0, 'excerpt' => null],
        ['id' => 'three', 'platform' => 'instagram', 'format' => 'reel', 'observation_hours' => 24, 'views' => 300, 'reactions' => 90, 'comments' => 0, 'shares' => 0, 'excerpt' => null],
    ];

    $scored = (new ScoreGoodformPosts)->execute($posts);

    expect(array_column($scored, 'score'))->toBe([17, 50, 83]);
    expect(array_column($scored, 'cohort_size'))->toBe([3, 3, 3]);
});

it('withholds scores when fewer than three posts share platform format and observation time', function () {
    $posts = [
        ['id' => 'one', 'platform' => 'instagram', 'format' => 'reel', 'observation_hours' => 24, 'views' => 100, 'reactions' => 10, 'comments' => 0, 'shares' => 0, 'excerpt' => null],
        ['id' => 'two', 'platform' => 'instagram', 'format' => 'reel', 'observation_hours' => 48, 'views' => 200, 'reactions' => 20, 'comments' => 0, 'shares' => 0, 'excerpt' => null],
        ['id' => 'three', 'platform' => 'x', 'format' => 'text', 'observation_hours' => 24, 'views' => 300, 'reactions' => 30, 'comments' => 0, 'shares' => 0, 'excerpt' => null],
    ];

    $scored = (new ScoreGoodformPosts)->execute($posts);

    expect(array_column($scored, 'score'))->toBe([null, null, null]);
});
