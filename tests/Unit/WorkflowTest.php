<?php
declare(strict_types=1);

namespace BlogSite\Tests;

use BlogSite\Auth\Authorization as A;
use BlogSite\Auth\Identity;
use BlogSite\Editorial\{Status, Version, Workflow, WorkflowDenied};
use PHPUnit\Framework\TestCase;

final class WorkflowTest extends TestCase
{
    private function who(string $oid, string ...$roles): Identity
    {
        return new Identity('t', $oid, $oid, $roles);
    }

    private function inReview(): Version
    {
        $w = new Workflow();
        $v = new Version(Status::Draft, 'h1', []);
        $v = $w->edit($v, $this->who('author', A::AUTHOR), 'h1');
        return $w->submitForReview($v, $this->who('author', A::AUTHOR));
    }

    public function testHappyPath(): void
    {
        $w = new Workflow();
        $v = $w->approve($this->inReview(), $this->who('rev', A::REVIEWER));
        $this->assertSame(Status::Approved, $v->status);
        $v = $w->publish($v, $this->who('pub', A::PUBLISHER));
        $this->assertSame(Status::Published, $v->status);
        $this->assertSame(Status::Archived, $w->archive($v, $this->who('pub', A::PUBLISHER))->status);
    }

    public function testAuthorCannotReviewOwnChange(): void
    {
        $this->expectException(WorkflowDenied::class);
        (new Workflow())->approve($this->inReview(), $this->who('author', A::REVIEWER, A::AUTHOR));
    }

    public function testSinglePersonExceptionMustBeExplicit(): void
    {
        $v = (new Workflow(true))->approve($this->inReview(), $this->who('author', A::REVIEWER, A::AUTHOR));
        $this->assertSame(Status::Approved, $v->status);
    }

    public function testChangeAfterApprovalInvalidatesIt(): void
    {
        $w = new Workflow();
        $approved = $w->approve($this->inReview(), $this->who('rev', A::REVIEWER));
        $changed = $w->edit($approved, $this->who('ed', A::EDITOR), 'h2');
        $this->assertSame(Status::Draft, $changed->status);
        $this->assertNull($changed->approvedHash);
        $this->expectException(WorkflowDenied::class);
        $w->publish($changed, $this->who('pub', A::PUBLISHER));
    }

    public function testPublishRejectsHashMismatch(): void
    {
        $tampered = new Version(Status::Approved, 'h2', ['author'], 'h1', 'rev');
        $this->expectException(WorkflowDenied::class);
        (new Workflow())->publish($tampered, $this->who('pub', A::PUBLISHER));
    }

    public function testAgentCanNeverReviewOrPublish(): void
    {
        $w = new Workflow(true);
        $agentWithAllRoles = $this->who('bot', A::AGENT, A::REVIEWER, A::PUBLISHER);
        $this->expectException(WorkflowDenied::class);
        $w->approve($this->inReview(), $agentWithAllRoles);
    }

    public function testAgentCannotPublishApproved(): void
    {
        $approved = new Version(Status::Approved, 'h1', ['author'], 'h1', 'rev');
        $this->expectException(WorkflowDenied::class);
        (new Workflow())->publish($approved, $this->who('bot', A::AGENT, A::PUBLISHER));
    }

    public function testAdminMayReviewButNeverPublish(): void
    {
        $this->assertSame(\BlogSite\Editorial\Status::Approved, (new Workflow())->approve($this->inReview(), $this->who('adm', A::ADMIN))->status);
        $this->expectException(WorkflowDenied::class);
        (new Workflow())->publish($this->inReview(), $this->who('adm', A::ADMIN));
    }

    public function testAssignedReviewerMayApproveWithoutGlobalRoleButAgentNever(): void
    {
        $this->assertSame(\BlogSite\Editorial\Status::Approved, (new Workflow())->approve($this->inReview(), $this->who('ed', A::EDITOR), true)->status);
        $this->expectException(WorkflowDenied::class);
        (new Workflow())->approve($this->inReview(), $this->who('ag', A::AGENT), true);
    }

    public function testPublishOnlyFromApproved(): void
    {
        $this->expectException(WorkflowDenied::class);
        (new Workflow())->publish($this->inReview(), $this->who('pub', A::PUBLISHER));
    }

    public function testPublishedVersionIsImmutable(): void
    {
        $w = new Workflow();
        $pub = new Version(Status::Published, 'h1', ['a'], 'h1', 'r');
        $this->expectException(WorkflowDenied::class);
        $w->edit($pub, $this->who('ed', A::EDITOR), 'h9');
    }

    public function testRejectReturnsToDraft(): void
    {
        $v = (new Workflow())->reject($this->inReview(), $this->who('rev', A::REVIEWER));
        $this->assertSame(Status::Draft, $v->status);
    }
}
