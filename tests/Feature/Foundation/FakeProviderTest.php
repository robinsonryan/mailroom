<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;
use RobinsonRyan\Mailroom\Data\OutgoingAttachment;
use RobinsonRyan\Mailroom\Data\OutgoingMessage;
use RobinsonRyan\Mailroom\Enums\ChangeKind;
use RobinsonRyan\Mailroom\Exceptions\CursorExpired;
use RobinsonRyan\Mailroom\Exceptions\MailboxDisconnected;
use RobinsonRyan\Mailroom\Exceptions\ProviderUnavailable;
use RobinsonRyan\Mailroom\Mailroom;
use RobinsonRyan\Mailroom\Testing\FakeProvider;

beforeEach(function (): void {
    $this->fake = FakeProvider::install();
    $this->mailbox = app(Mailroom::class)->connect('info@example.com', 'shop-info');
});

it('reports new messages and label changes after a cursor, as Gmail history does', function (): void {
    $cursor = $this->fake->currentCursor($this->mailbox);
    $id = $this->fake->deliver('info@example.com');
    $this->fake->personLabels('info@example.com', $id, add: ['Invoices/Invoice']);

    $page = $this->fake->history($this->mailbox, $cursor);

    expect(array_map(fn ($c) => $c->kind, $page->changes))->toBe([ChangeKind::MessageAdded, ChangeKind::LabelAdded])
        ->and($page->changes[1]->labels)->toBe(['Invoices/Invoice'])
        ->and($this->fake->history($this->mailbox, $page->cursor)->changes)->toBe([]);
});

it('throws CursorExpired for history it no longer holds', function (): void {
    $cursor = $this->fake->currentCursor($this->mailbox);
    $this->fake->deliver('info@example.com');
    $this->fake->expireHistory('info@example.com');

    $this->fake->history($this->mailbox, $cursor);
})->throws(CursorExpired::class);

it('throws MailboxDisconnected once disconnected', function (): void {
    $this->fake->disconnect('info@example.com');

    $this->fake->currentCursor($this->mailbox);
})->throws(MailboxDisconnected::class);

it('cuts summary text to the limit and lists attachment names', function (): void {
    $id = $this->fake->deliver('info@example.com', text: str_repeat('a', 50), attachments: [['name' => 'INV-1.pdf', 'mime' => 'application/pdf', 'bytes' => 'x']]);

    $summary = $this->fake->summary($this->mailbox, $id, 10);

    expect($summary->text)->toBe('aaaaaaaaaa')->and($summary->attachmentNames)->toBe(['INV-1.pdf']);
});

it('records what it sends, attachments included, and gives each send its own id', function (): void {
    $estimate = new OutgoingMessage(['dana@example.com'], 'Estimate', 'Attached.', attachments: [new OutgoingAttachment('Estimate.pdf', 'application/pdf', '%PDF')]);
    $receipt = new OutgoingMessage(['lee@example.com'], 'Receipt', 'Thanks.');

    $first = $this->fake->send($this->mailbox, $estimate);
    $second = $this->fake->send($this->mailbox, $receipt);

    expect($first)->not->toBe($second)
        ->and($this->fake->sent)->toBe([
            ['mailbox' => 'info@example.com', 'message' => $estimate],
            ['mailbox' => 'info@example.com', 'message' => $receipt],
        ]);

    $this->fake->assertSentCount(2);
    $this->fake->assertSent(fn (OutgoingMessage $m, string $mailbox): bool => ($m->attachments[0]->filename ?? null) === 'Estimate.pdf' && $mailbox === 'info@example.com');
});

it('fails assertSent when no sent message matches, and when nothing was sent', function (): void {
    expect(fn () => $this->fake->assertSent())->toThrow(ExpectationFailedException::class);

    $this->fake->send($this->mailbox, new OutgoingMessage(['dana@example.com'], 'Estimate', 'Body'));

    expect(fn () => $this->fake->assertSent(fn (OutgoingMessage $m): bool => $m->subject === 'Invoice'))->toThrow(ExpectationFailedException::class);
});

it('fails assertNothingSent and a wrong assertSentCount once something was sent', function (): void {
    $this->fake->assertNothingSent();
    $this->fake->assertSentCount(0);

    $this->fake->send($this->mailbox, new OutgoingMessage(['dana@example.com'], 'Estimate', 'Body'));

    expect(fn () => $this->fake->assertNothingSent())->toThrow(ExpectationFailedException::class)
        ->and(fn () => $this->fake->assertSentCount(2))->toThrow(ExpectationFailedException::class);
});

it('refuses sends with the given failure, recording nothing, until it recovers', function (): void {
    $this->fake->failSendsWith(new ProviderUnavailable('Gmail answered HTTP 400.'));

    expect(fn () => $this->fake->send($this->mailbox, new OutgoingMessage(['dana@example.com'], 'Estimate', 'Body')))
        ->toThrow(ProviderUnavailable::class, 'Gmail answered HTTP 400.');
    $this->fake->assertNothingSent();

    $this->fake->recover();
    $this->fake->send($this->mailbox, new OutgoingMessage(['dana@example.com'], 'Estimate', 'Body'));

    $this->fake->assertSentCount(1);
});

it('refuses to send from a disconnected mailbox', function (): void {
    $this->fake->disconnect('info@example.com');

    expect(fn () => $this->fake->send($this->mailbox, new OutgoingMessage(['dana@example.com'], 'Estimate', 'Body')))
        ->toThrow(MailboxDisconnected::class);
    $this->fake->assertNothingSent();
});
