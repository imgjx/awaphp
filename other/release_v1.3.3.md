# v1.3.3 — real zero-eval build, dynamic gates in methods, VM infinite-loop fix

This release completes the **real zero-`eval` build** and fixes the correctness bugs found
during the audit. No configuration changes are required — everything is a fix or a safety
improvement.

## 1. The build step no longer evaluates user source

A static scan of `src/` for the `T_EVAL` token now finds exactly **one** `eval` — inside
`src/Vm/runtime.php`, the interpreter emitted *into the artifact* for the customer's machine.
The builder itself evaluates no uploaded source at all.

An online obfuscator that runs `eval()` on user-supplied code is, in effect, a free webshell
injector. A self-contained expression parser + evaluator (`src/Support/ExprEval.php`,
`src/Support/PhpLiteral.php`) now covers every construct the build-time constant folder and
logic verifier need. It was checked differentially against native PHP: 74 directed cases
plus 6000 randomized expressions, zero divergence.

## 2. `EnvGate` is dynamic inside methods too

The old `buildGate()` used a real probe only at file scope. Inside a function, method or
closure it emitted

```php
((PHP_VERSION_ID >> 8) ^ $k) & 1
```

— a compile-time constant that `php -l` and any static analyser fold to `if (true)`. Real
framework code lives almost entirely in methods, so only a few top-level `echo`s got the
dynamic gate. A precise `functionScopeMap()` now tells method bodies apart from top-level
nested blocks; method bodies use

```php
((int)hrtime(true) ^ $k) & 1
```

a monotonic nanosecond clock probed at runtime, different on every evaluation.

## 3. Two decoy "always-true" conditions that were not

The decoy layer promised truth guaranteed by expression structure, independent of any local
machine value. Two conditions broke that promise:

* `(int)date('Y') > <threshold up to 2025>` — on a machine whose clock is earlier than the
  threshold (container snapshot, unsynced server) the condition is false and the decoy's
  fake value leaks out.
* `(int)$x < PHP_INT_MAX` with the false branch `$x === PHP_INT_MAX` — false when the
  echoed value is exactly `PHP_INT_MAX`.

Both are now structurally true (`>=1` / `<1`, and `<=PHP_INT_MAX` / `>PHP_INT_MAX`).

## 4. `transformRange` keeps its context on recursion

`tryUnaryNot`, `tryCompare` and `tryBool` used to recurse with a fresh `LogicCtx()` and
`transformNumbers=false`, discarding the original position's `const` / `declare` /
name-reference state — a latent way for a `const X = ...` to sprout function calls. Per-position
context flags now flow through `sliceCtx()` into every recursive slice, so recursion can run
with number rewriting enabled safely.

## 5. NAN-safe, short-circuit-preserving logic rewrites

`>` / `>=` now swap operands before the `<=>`-based rewrite. (`NAN <=> x` is always `1`, while
`NAN > x` is always false — the previous form was not equivalent for NAN.) `&&` / `||` use
ternary forms that preserve PHP's short-circuit semantics. `verifyExpr()` samples now include
NAN / INF / -INF so these invariants stay covered.

## 6. VM: bare block + infinite loop no longer hangs the artifact

A bare `{ ... }` block whose content starts with `{`, sitting inside a `for(;;)` / `while(true)`
loop, made `Cursor::untilMatchBrace()` consume one `{` too many and leave the outer `}` in the
token stream. `compileIf()` then dropped the entire `else` branch — including its `break` — and
the artifact spun forever. `untilMatchBrace()` now has an explicit contract (the caller consumes
the opening `{`), and the two callers that relied on the old implicit consumption were updated.
This was a pre-existing defect, triggered by the `decoy` + `statemachine` + `shell:vm`
combination on ultra (salt-dependent).

## Also fixed

* Unknown string escapes (`\d`, `\w`, Windows paths): a strict `PhpLiteral` decoder replaces
  `stripcslashes()`, which used to silently drop the backslash.
* Numeric literals with `_` / `0o` / legacy octal in the zero-eval constant folder.
* `break N` / `continue N` with `_` digit separators.
* A boundary space after `T_OPEN_TAG` in the statement-level fallback path.

## Test results

All green on PHP 8.3:

| suite | result |
|---|---|
| `run_tests` | 55 / 55 |
| `logic_smoke` | 60 / 60 |
| `v132_features` | 42 / 42 |
| `v133_bugs` | 34 / 34 |
| `v133_fixes` | 18 / 18 |
| `vm_selfcheck` | 12 / 12 |
| `vm_smoke`, `vm_comprehensive` | all green |

## Upgrading

No configuration changes are required. Everything in this release is a bug fix or a safety
improvement.

Known limitation (pre-existing since v1.3.2): in VM presets (high / max / ultra), a value
written via `$GLOBALS['k']` and then read as a bare `$k` in the same request does not sync —
use `global $k` or read back through `$GLOBALS['k']`.
