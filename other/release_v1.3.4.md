# v1.3.4 — VM semantics & reference fidelity, cross-file collaboration, shell scope isolation

This release focuses on making heavily VM-obfuscated, multi-file projects run identically to
native PHP — up to and including **obfuscating the obfuscator with itself at `ultra` and then
using that obfuscated obfuscator to obfuscate other multi-file projects**. No configuration
changes are required.

## 1. Array spread and `\u{...}` escapes

- Array unpacking (`[...$a, ...$b]`) in VM literals now preserves string keys and re-indexes
  integer keys (and implicit null-key entries) according to native PHP semantics.
- `"\u{...}"` decoding in `StringEncoder` and the VM literal decoder previously advanced the
  cursor by `2 + strlen(match) + 2`, silently swallowing the two characters after a Unicode
  escape. The cursor now advances by exactly `2 + strlen(match)`.

## 2. VM semantics and reference fidelity

- **Assignment expressions.** Plain assignments used `DUP` on a `[container, key, value]`
  stack, corrupting expressions like `($arr['k'] = 9)`. Assignment expressions now store via
  deterministic temporaries and push the assigned value back; chained, compound, object
  property, and reference assignments match native PHP.
- **Property-offset lvalues.** `$obj->prop[$key]` and `$obj->prop[]` now compile to pure
  bytecode (`INDEX_SET` / `ARRAY_PUSH` + `PROPSET`), including on the left side of `return`.
- **Reference returns.** `function &` methods track `curReturnsRef` (restored via `finally`),
  bridge back reference return slots through CPV `function &` wrappers, and survive
  `FunctionSplitter` without their `return`s being extracted into by-value helper calls.
  Cross-file reference-returning functions emit `function &` native stubs and write results
  back through the caller's reference.
- **Strings are never coerced to arrays by reference/index helpers.** `MAKE_REF_EL` previously
  reset non-array bases (`$s[0]` passed as an argument) to `[]`, corrupting caller strings.
  It now binds real references only for arrays (auto-vivifying missing/null slots), and copies
  element values for string bases. `INDEX_SET` now performs native string offset assignment on
  string bases (which previously turned identifiers like `Salt::identifier`'s `$id` into arrays
  and poisoned variable naming downstream).
- **Other VM fixes.** Property-reference arguments such as `sort($o->items)` compile natively;
  local by-ref closure parameters receive lvalues; statement-level local `EVAL_STMT` is used
  for rare complex return expressions instead of whole-file fallback; `EVAL_STMT` closure
  binding skips internal classes like `stdClass`; bare `while` loops patch `continue` targets
  correctly; interpolated cursor offsets for `$this` receiver checks and class-scoped
  expressions are tightened.

## 3. Cross-file and namespace collaboration

- **Real function entry points.** Plain VM output is wrapped by `FunctionStubber` so top-level
  named functions exist as real PHP functions — enabling cross-file direct calls, `use function`,
  string callbacks, and `function_exists`.
- **Namespace functions and by-ref calls.** Namespace functions are no longer renamed, keeping
  `use function` imports, qualified `T_NAME_QUALIFIED` calls, and `call_user_func` strings
  consistent. Cross-file by-ref function signatures are shared via `SymbolTable` so
  `FunctionCallEncoder` never converts reference calls into by-value `call_user_func`, and VM
  external calls receive correct reference flags. CLI short options with `=` (`-i=`, `-o=`,
  `-c=`) are also accepted.
- **Constants.** Namespace `const` declarations use FQCN `DEFINE`/`CONST_FETCH` with `use const`
  alias resolution and global short-name fallback.
- **Class-preserving VM (`ClassPreservingVm`) includes and CPV details.** Original top-level
  `require_once` / `include_once` statements are preloaded before generated class stubs, and
  `IncludeResolver` leaves files declaring `class` / `interface` / `trait` to native `INCLUDE_RT`
  so `use Trait` and `extends` in real stubs resolve. Static trait methods use the called
  subclass scope where appropriate.
- **Statement splitting and hoisting.** Adjacent `while (...) { ... } while (...) { ... }` loops
  are no longer merged into one statement (`T_WHILE` after `}` is a continuation only for
  `do { ... } while`); bracket-depth checks and `;` lookahead boundaries are fixed; namespace
  `declare()` hoisting is restricted to real prologue tokens and bracketed `namespace { ... }`
  blocks.

## 4. Shell scope isolation, constant expressions, and lint accuracy

- **Shell temporary variable isolation.** `EvalShell`, `GzEncoder`, and `AntiTamper` previously
  reused hardcoded short names like `$p`, `$d`, `$f`, `$gb`. Inside nested `eval` or VM
  `INCLUDE_RT` bridge closures (where frame variables may be bound by reference), those
  overwrote host variables. They now use `NameStyle::varName` names, and `NameStyle::varName`
  guarantees distinct names per label within an instance (eliminating birthday-paradox
  collisions between payload shards and decoys).
- **Anti-tamper guards.** The multi-point shutdown guard captures its hash via `use` by value
  instead of `$GLOBALS` (which fails when included inside a closure/bridge scope), and the
  guard bootstrap runs inside an IIFE so its locals never leak into the host scope.
- **Constant expression safety.** In PHP token streams, `const ECHO = ...`, `const PRINT = ...`,
  and `const RETURN = ...` produce `T_ECHO` / `T_PRINT` / `T_RETURN` tokens for the constant
  *name*. `SemanticRewriter` treated those as statement keywords and injected function calls
  (`array_sum`, `intdiv`, ...) into constant RHS expressions — a fatal
  `Constant expression contains invalid operations`. Number rewriting now only treats them as
  statement starts at real statement boundaries.
- **Lint accuracy.** `Lint` now counts `T_CURLY_OPEN` / `T_DOLLAR_OPEN_CURLY_BRACES` when
  tracking brace depth and accepts `php -l` (`No syntax errors`) as the authoritative verdict,
  eliminating false namespace-shape failures and spurious `shell:vm` / shell self-protection
  rollbacks. `Validator` no longer logs warnings for successful checks.

## 5. Fewer fallbacks and cheaper VM artifacts

- Built-in bytecode re-implementations of C functions (base64 helpers, etc.) are no longer
  linked implicitly into `shell:vm`: interpreting a single C call as tens of thousands of
  bytecode loop iterations slowed methods by 60–2500x and made self-bootstrapping appear to
  hang. They are now linked only when `vm_linker` or layer `modules` is explicitly configured;
  native function name hiding continues to be handled by the encrypted native table.
- Whitelisted directories also copy their non-PHP companion assets verbatim, so
  `--whitelist-dirs=src/Module/builtin` preserves the 73 module `.json` manifests alongside the
  raw module templates.

## 6. Verification summary

- **Self-bootstrap (first loop):** obfuscating the entire obfuscator with itself at `ultra`
  completed with **0 warnings**, **173/173** generated PHP files passing `php -l`, and
  `--info` / `--help` output byte-identical to the unmodified build.
- **Native multi-file matrix:** 4 multi-file projects covering cross-file `require`, classes,
  traits, interfaces, namespaces, `use function`, `use const`, string callbacks, and reference
  returns, built at `high` and `ultra` (**8/8**): **0 warnings**, 100% lint pass, exit code 0,
  stdout byte-identical to native baselines.
- **Cross-obfuscation matrix (second loop):** the *obfuscated* obfuscator from step 1 then
  obfuscated those same 4 multi-file projects at `high` and `ultra` (**8/8**): **0 warnings**,
  100% lint pass, exit code 0, stdout byte-identical to native baselines, and every declared
  symbol (`function_exists` / `class_exists` / `interface_exists` / `trait_exists`) verified
  present.
- **Regression suites:** `tests/v133_vm_semantics.php` (new, 44 assertions) plus the existing VM,
  module-link, control-flow, anti-tamper, anti-debug, and preset suites all pass. Three legacy
  version/string-shape assertions (`v1212_features` module prefix expectation, `v1214_features`
  lightweight-form string, `v1215_features` hardcoded `1.3.1` version check) already failed on
  pristine `v1.3.3` and are unchanged by this release.
