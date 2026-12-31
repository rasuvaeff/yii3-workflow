<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Workflow\Audit;

/**
 * Carries the current idempotency key from the caller down to
 * {@see AuditListener}.
 *
 * Workflow events do not forward the `$context` array of `apply()` in a form a
 * subscriber can rely on across Symfony versions, so the key travels in this
 * request-scoped holder instead. PHP-FPM runs one request per process, so the
 * scope is the request; in a long-running worker keep one instance per job.
 *
 * @api
 */
final class IdempotencyContext
{
    private ?string $key = null;

    /** @var array{string, object, string}|null workflow, subject and transition the key was given for */
    private ?array $owner = null;

    public function current(): ?string
    {
        return $this->key;
    }

    /**
     * The current key, if it was given for this very transition. A transition
     * a listener applies while the outer call still runs gets null: the key of
     * that call is not its key.
     */
    public function keyFor(string $workflow, object $subject, string $transition): ?string
    {
        return $this->owner === null || $this->owner === [$workflow, $subject, $transition] ? $this->key : null;
    }

    /**
     * @template T
     *
     * @param callable(): T $operation
     * @param array{string, object, string}|null $owner workflow name, subject and transition the
     *                                                  key belongs to; null gives it to every
     *                                                  transition applied during the operation
     *
     * @return T
     */
    public function during(
        ?string $key,
        callable $operation,
        ?array $owner = null,
    ): mixed {
        $previous = [$this->key, $this->owner];
        [$this->key, $this->owner] = [$key, $owner];

        try {
            return $operation();
        } finally {
            [$this->key, $this->owner] = $previous;
        }
    }
}
