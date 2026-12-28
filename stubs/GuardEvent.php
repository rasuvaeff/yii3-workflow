<?php

declare(strict_types=1);

namespace Symfony\Component\Workflow\Event;

use Symfony\Component\EventDispatcher\Event;

/**
 * Psalm-only overlay for symfony/workflow's `GuardEvent` — never autoloaded.
 *
 * 8.1 ships the class as `@template T of object` without a default, so under
 * Psalm >= 7.46 a signature naming the bare class is a `MissingTypeArguments`,
 * while the same signature with a type argument fails on 6.4/7.4, where the
 * class declares no template at all (`TooManyTemplateParams`). The default
 * below is the one Symfony itself added in 8.2; it makes every supported
 * version read the same. Psalm merges this docblock into the real class and
 * keeps the vendor's methods.
 *
 * @template T of object = object
 */
class GuardEvent extends Event {}
