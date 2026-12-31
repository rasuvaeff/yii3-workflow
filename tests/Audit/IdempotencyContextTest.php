<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Workflow\Tests\Audit;

use Rasuvaeff\Yii3Workflow\Audit\IdempotencyContext;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(IdempotencyContext::class)]
final class IdempotencyContextTest
{
    public function hasNoKeyByDefault(): void
    {
        Assert::null((new IdempotencyContext())->current());
    }

    public function exposesTheKeyForTheDurationOfTheOperation(): void
    {
        $context = new IdempotencyContext();

        $seen = $context->during('req-1', static fn(): ?string => $context->current());

        Assert::same($seen, 'req-1');
        Assert::null($context->current());
    }

    public function restoresTheOuterKeyAfterNesting(): void
    {
        $context = new IdempotencyContext();

        $inner = $context->during('outer', static fn(): ?string => $context->during(
            'inner',
            static fn(): ?string => $context->current(),
        ));

        Assert::same($inner, 'inner');
        Assert::null($context->current());
    }

    public function aKeyWithAnOwnerIsForThatTransitionOnly(): void
    {
        $context = new IdempotencyContext();
        $subject = new \stdClass();

        $keys = $context->during('req-1', static fn(): array => [
            $context->current(),
            $context->keyFor('order', $subject, 'pay'),
            $context->keyFor('invoice', $subject, 'pay'),
            $context->keyFor('order', new \stdClass(), 'pay'),
            $context->keyFor('order', $subject, 'ship'),
            $context->during('req-2', static fn(): ?string => $context->keyFor('order', $subject, 'ship')),
            $context->keyFor('order', $subject, 'ship'),
        ], ['order', $subject, 'pay']);

        Assert::same($keys, ['req-1', 'req-1', null, null, null, 'req-2', null]);
        Assert::null($context->keyFor('order', $subject, 'pay'));
    }

    public function clearsTheKeyWhenTheOperationThrows(): void
    {
        $context = new IdempotencyContext();

        try {
            $context->during('req-1', static function (): void {
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
            Assert::null($context->current());

            return;
        }

        Expect::exception(\RuntimeException::class);
    }
}
