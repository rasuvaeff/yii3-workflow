# AGENTS.md — yii3-workflow

Guidance for AI agents working on this package. Read before changing code.

## What this is

`rasuvaeff/yii3-workflow` (namespace `Rasuvaeff\Yii3Workflow`) is glue, not an
engine: the state machine is `symfony/workflow`. The package supplies what the
standalone component lacks in a Yii3 application — a registry of workflows by
name built from `params.php`, a marking store for private backed-enum status
properties, a bridge from Symfony's name-based event dispatch to the
application's PSR-14 dispatcher, a transition history, replay protection, and a
`workflow:dump` command.

Public API: `WorkflowRegistry`, `WorkflowFactory`, `IdempotentWorkflow`,
`EnumMarkingStore`, `WorkflowEventDispatcher`, `SubjectIdentity`,
`TransitionGuard`, `Audit\{TransitionLog, TransitionRecord,
InMemoryTransitionLog, AuditListener, IdempotencyContext,
DuplicateIdempotencyKey, TransitionReplayed}`, `Command\WorkflowDumpCommand`.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. The single scoped
   `MixedAssignment` handler in `psalm.xml` covers one untyped third-party
   boundary and is documented there — do not widen it.
3. **Do not reimplement symfony/workflow.** If a feature exists upstream, wire
   it; the value of this package is the integration, and every line of engine
   logic added here is a line someone must own forever.
4. **Preserve the public contract.** Update README.md + README.ru.md + llms.txt
   + tests with any API change.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make: `make build`, `make cs-fix`, `make psalm`, `make test`,
`make test-coverage`, `make mutation`, `make release-check`.
`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## Invariants & gotchas

- **The dispatcher contract is Symfony's, the implementation is the app's.**
  `Workflow` type-hints `Symfony\Contracts\EventDispatcher\EventDispatcherInterface`
  (name-aware), so a PSR-14 dispatcher cannot be passed directly. That is why
  `WorkflowEventDispatcher` exists. The package requires
  `symfony/event-dispatcher-contracts`, never `symfony/event-dispatcher`.
- **Forward each event once.** Workflow dispatches every event three times
  (`workflow.guard`, `workflow.duel.guard`, `workflow.duel.guard.activate`).
  `WorkflowEventDispatcher` forwards only the generic name; adding the others
  would call class-based PSR-14 listeners three times per check.
- **`IdempotentWorkflow` must NOT implement `WorkflowInterface`.** That
  interface gained `getEnabledTransition()` in the 7.x line; implementing it
  breaks the `^6.4 || ^7.0 || ^8.0` range. It is a decorator with `workflow()`
  as the escape hatch.
- **`TransitionLog` is a swappable interface — the package must not bind it**
  in `config/di.php` (`yiisoft/config` rejects two vendor packages defining one
  key in a group). It is injected with `Reference::optional()`; everything works
  without it, minus history and replay detection.
- **State machine transitions have exactly one source.** `from: [a, b]` is
  expanded into one `Transition` per source before validation; without that
  expansion Symfony silently never enables the transition. Symfony's
  `StateMachineValidator`/`WorkflowValidator` runs on every build — keep it.
- `EnumMarkingStore` walks up the class hierarchy to find the property and
  rejects uninitialized or non-enum values loudly; it refuses multi-place
  markings, because an enum property cannot hold two states.
- The audit trail exists only because `symfony/workflow` stores the current
  marking and nothing else. `AuditListener` skips subjects without
  `SubjectIdentity` rather than inventing an id.
- Idempotency has TWO layers: the pre-flight `hasIdempotencyKey()` lookup and
  `append()` throwing `DuplicateIdempotencyKey` when a backend's unique
  constraint fires; `applyOnce()` turns the latter into `false`. Never
  "simplify" that catch away — the lookup alone is check-then-act and loses
  races. The subject is already mutated when the constraint rejects the write,
  so the documented recipe (wrap in a transaction) is part of the contract.
- `applyOnce()` refuses a key its wiring cannot honour with a `LogicException`,
  never a silent pass: no bound `TransitionLog`, no `IdempotencyContext`, and —
  verified with a post-apply `hasIdempotencyKey()` lookup — a workflow whose
  dispatcher has no `AuditListener` sharing that log and context. The post-apply
  check is what makes hand-assembled, half-wired decorators loud; do not remove
  it to save a query.
- An idempotency key is scoped to (workflow, subject), not to a transition:
  the same key with a different transition is reported as a replay (`false`).
- The key belongs to the transition it was given for. A listener may apply
  another one while `applyOnce()` runs, so `AuditListener` asks
  `IdempotencyContext::keyFor()`, not `current()`: given to both, one record was
  refused, `applyOnce()` said `false` and the subject was never saved. A key set
  by hand with `during()` and no owner still reaches every transition. Not
  covered, only documented: a nested call of the same transition on the same
  subject still gets the key.
- Every skipped replay dispatches `Audit\TransitionReplayed` to the app's
  PSR-14 dispatcher (when bound); `storageDecided` distinguishes the pre-flight
  hit from a race the unique constraint decided. Keep the dispatch on BOTH
  `return false` paths.
- Guards may extend `TransitionGuard` (workflow/transition filtering in the
  base, `__invoke` is final); a bare PSR-14 listener stays supported — the base
  class is sugar, not a contract.
- Definition metadata (`metadata`, `placesMetadata`, per-transition `metadata`)
  lands in an `InMemoryMetadataStore`; state-machine expansion attaches the
  transition metadata to EVERY expanded copy, and `placesMetadata` keys are
  validated against the place list.
- `EnumMarkingStore` rejects values that are not cases of the CONFIGURED enum
  class — including a different enum whose value collides with a place name.
- `workflow:dump` picks the diagram flavour from the built workflow
  (`instanceof StateMachine`): state machines get direct edges, Petri nets get
  explicit transition nodes. There is no separate `workflow-dot` format.
- `IdempotencyContext` is request-scoped mutable state, deliberately: workflow
  events do not carry `apply()`'s `$context` in a form a listener can rely on
  across Symfony versions. In a long-running worker, keep one instance per job.
- `config/di.php` is covered by neither psalm (src-only), nor cs, nor the type
  checker — `tests/ConfigWiringTest.php` exercises it inside the build gate.
  Keep that test in sync with the definitions.
- **`stubs/GuardEvent.php` is a Psalm-only overlay, never autoloaded.**
  symfony/workflow 8.1 ships `GuardEvent` as `@template T of object` with no
  default: under Psalm >= 7.46 a bare `GuardEvent` in a signature is
  `MissingTypeArguments` on PHP 8.4/8.5, while 6.4/7.4 (PHP 8.3) declare no
  template and reject a type argument (`TooManyTemplateParams`). The stub
  carries the default Symfony added in 8.2, so every supported version reads
  the same, and `TransitionGuard::guard()` is typed `GuardEvent<object>`. Drop
  the stub together with support for `symfony/workflow` < 8.2, not before.
- Benchmarks separate the cold path (building a workflow: parsing + validation)
  from the hot path (`apply`/`can` on a prebuilt one) and share the workflow via
  a static. Merging them would hide the hot path behind construction cost.
- Test doubles come from `yiisoft/test-support`: `StaticClock` (wrapped by
  `tests/Support/Clocks`) and `SimpleEventDispatcher`. Do not hand-roll PSR
  doubles here — `SimpleEventDispatcher::isInstanceOfTriggered($class, $times)`
  is also what proves the bridge delivers one event per check.
- `rector.php` skips `ExplicitNullableObjectInstanceRector`: it rewrites
  `=== null` into `!$x instanceof Vendor\Fqcn`. Keep null checks as `=== null`.
- `infection.json5` gates at MSI 100 with a few documented per-method `ignore`
  entries for provably equivalent mutants (enum casts, marking count,
  `array_values()` on a sequential array). Add an ignore only with a written
  argument; never to cover a missing test.
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types.
- `examples/` is part of the public contract: keep scripts runnable and update
  `examples/README.md` when example usage changes.
- **CI steps live in [`rasuvaeff/ci`](https://github.com/rasuvaeff/ci).** The
  workflows here keep the jobs, their names and the PHP matrix, and call
  `rasuvaeff/ci/<action>@v1`. Fix a step there, not here. Job names are
  required checks and `release.yml` looks them up: do not rename them. Any
  other `uses:` must reference a 40-char commit SHA with a `# vN` comment.
  Verify with `zizmor --persona=auditor .github/`.

## When you finish

- Update `README.md` **and `README.ru.md`** (both languages, same commit; and
  `examples/` if usage changed); update `CHANGELOG.md` when releasing.
- Re-run `composer build`; if the change affects public API or release safety,
  also run `make release-check`. Paste the output.
