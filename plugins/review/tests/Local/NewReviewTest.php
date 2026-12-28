<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Tests\Local;

use PHPUnit\Framework\TestCase;
use Porta\GitPlugin\Process\GitProcessRunner;
use Porta\GitPlugin\Process\ProcessLane;
use Porta\ReviewPlugin\Local\LocalReviews;
use Porta\ReviewPlugin\Local\NewReview;
use Porta\ReviewPlugin\Model\Anchor;
use Porta\ReviewPlugin\Source\Sources;
use Porta\Tests\Support\TempProject;

final class NewReviewTest extends TestCase
{
    public function testAFirstCommentStartsAReviewNamedAfterItsAuthorAndPicksIt(): void
    {
        $project = new TempProject();
        $reviews = new LocalReviews($project->dir);
        $sources = new Sources($project->dir, new GitProcessRunner($project->dir), new ProcessLane(), $reviews, static fn (): string => '', static fn (): string => '', static fn (): ?string => null);
        $new = new NewReview($reviews, $sources, static fn (): string => 'Ada Lovelace');

        $sources->pull = 42; // one that could not be read

        $this->assertNull($new->start(new Anchor('a.php', 3, lineText: 'x'), body: 'Why?'));
        $this->assertNull($sources->pull, 'or the new review would not be the one shown');
        $this->assertNull($new->start(null, body: 'Overall fine.'));

        $this->assertSame('Ada-Lovelace', $sources->picked);
        $review = $reviews->read('Ada-Lovelace');
        $this->assertSame(['a.php', 3, 'Why?'], [$review?->threads[0]->anchor->path, $review?->threads[0]->anchor->line, $review?->threads[0]->first()->body]);
        $this->assertSame('Overall fine.', $review?->conversation[0]->body);
    }

    public function testACommentThatCannotBeWrittenSaysSoAndPicksNothing(): void
    {
        $project = new TempProject();
        $elsewhere = new TempProject();
        \symlink($elsewhere->dir, $project->path('.porta'));
        $reviews = new LocalReviews($project->dir);
        $sources = new Sources($project->dir, new GitProcessRunner($project->dir), new ProcessLane(), $reviews, static fn (): string => '', static fn (): string => '', static fn (): ?string => null);

        $this->assertSame('Could not write the comment', new NewReview($reviews, $sources, static fn (): string => 'a')->start(null, body: 'x'));
        $this->assertNull($sources->picked);
        $this->assertSame([], \glob($elsewhere->path('*')));
    }
}
