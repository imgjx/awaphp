# v1.3.2 — top-level variable packing, mbstring-free builds, reference semantics

## 1. The cheapest layer yet: `varpack` (on by default)

The first screenful of an artifact is usually its most readable part:

```php
$cfg = ['dsn' => 'mysql:host=127.0.0.1;dbname=shop', 'key' => 'A1B2C3D4E5'];
```

Every "cheap" preset has to leave that alone — turning it into `base64_decode()` costs a decoder call per
string, and the cost is paid on every request. `varpack` splits the literal into constant fragments instead:

```php
$cfg = ['dsn' => 'mysql:'.'host=127'.'.0.0.1;db'.'name=shop', 'key' => 'A1B'.'2C'.'3D4'.'E5'];
```

PHP folds constant concatenation **at compile time**. That means:

| property | effect |
|---|---|
| runtime cost | **zero instructions** — the fragments are gone before the file runs |
| artifact size | unchanged (a `.` is a byte, so is a quote; the split is size-neutral) |
| behaviour | byte-identical output — the string is the same string |
| execution profile | unchanged — no decoders, no allocations, no new function calls |

It is also the only layer that helps the `min` preset, which ships no string decoder at all: a `min` artifact
of a config-heavy file used to be readable top to bottom, and now the values are shattered into fragments
that still have to be reassembled by hand.

**Scope is deliberately narrow.** Only string literals on the right-hand side of a *global-scope assignment*
are rewritten. Everything else is off limits:

* function bodies, closures, arrow-function bodies, class bodies — they belong to the `string` layer, and
  rewriting locals only makes the artifact longer;
* constant-expression positions (`const`, class constants, parameter and property defaults, enum cases,
  attribute arguments) — checked through the same `ConstExprScan` the string layers use;
* strings immediately followed by `=>` (array keys, `match` arms) — keys stay readable, values do not;
* strings shorter than `--var-pack-min` (default 3 bytes), empty strings and whitespace-only strings.

Splits are salt-derived, so the same salt reproduces the same artifact byte for byte. Each fragment picks
single or double quotes independently (with `\`, `'`, `"` and `$` re-escaped so the value is unchanged), and
the occasional empty fragment or redundant parenthesis is mixed in.

Wiring: a new `varpack` token layer, inserted ahead of `string` in all six presets (after that layer runs, the
plaintext is already encoded and there is nothing left to split), plus the same ordering in the flat CLI
pipeline.

Switches: `--var-pack` / `--no-var-pack`, `--var-pack-segments=N` (2–6, default 3), `--var-pack-min=N`
(default 3, `0` = no limit).

## 2. Builds no longer require mbstring

`RuntimeGenerator`, `StringEncoder`, `IncludeResolver` and `StringRuntimeAssembler` called `mb_chr()` /
`mb_substr()` directly. mbstring is an **optional** extension: on a `--disable-mbstring` build, an Alpine
`php:cli` image, or a trimmed panel PHP, every VM build died with

```
PHP Fatal error: Uncaught Error: Call to undefined function mb_chr()
```

before writing a single byte of output — not a degradation, a hard stop on `high` / `max` / `ultra`.

A dependency-free `Utf8` helper (pure bit arithmetic: codepoint → UTF-8 bytes, codepoint-indexed character
access) now backs all four call sites. The tool needs nothing beyond `tokenizer` and `zlib`.

## 3. The VM dropped array-element references

```php
$a = [1, 2];
$r = [&$a[0], &$a[1]];
$r[0] = 10; $r[1] = 20;
echo $a[0], $a[1];      // native: 1020 — v1.3.1 VM: 12
```

The operand stack encrypts every value with `serialize()` before storing it. `serialize()` **dereferences** a
lone reference element (`a:1:{i:0;i:1;}`), so `unserialize()` re-creates it as a plain value, detached from
`$a[0]`. Arrays that actually contain reference elements are now detected with
`ReflectionReference::fromArrayElement()` (bounded to 128 keys, so large payloads keep the encrypted path) and
pushed as plain values — PHP's copy-on-write preserves element references there. Fixed in all three stack
implementations: the reference runtime, the closure stack and the JIT inline encoder.

## 4. `EVAL_STMT` fallback carried the open tag

Statement-level fallback hands the statement text straight to `eval()`, which rejects `<?php`. A statement
that fell back *and* happened to be the first statement of the file (its token slice starts at `T_OPEN_TAG`)
produced `syntax error, unexpected token "<"` — a fatal artifact. `detokenize()` now strips `T_OPEN_TAG` and
rewrites `<?=` as `echo`.

## 5. By-reference parameters bound to a complex lvalue

`function f(&$x){ … }` called as `f($a[0])` compiled to a by-value push: the callee wrote into a temporary,
`$a` never changed, and nothing warned. The compiler now consults the VM function's own signature
(`sigCache[...]['refs']`) on top of the native `NATIVE_REF_POS` table. Since a statement-level `eval` cannot
call a function that only exists inside the VM, this case escalates to a **file-level** fallback — every other
protection layer stays, and the output stays correct.

## Test results

New `tests/v132_features.php` — 42 assertions covering split shape, byte-equality across escapes / CJK / emoji
/ NUL, scope boundaries (const, parameter and property defaults, method / closure / arrow bodies), array keys,
`--no-var-pack`, determinism under a fixed salt, all four levels and `--repeat=2`.

Everything below passes on PHP 8.3 **without mbstring** installed:

| suite | result |
|---|---|
| `v132_features` | 42 / 42 |
| `vm_ref_e2e` | 14 / 14 |
| `vm_builtin_modules` | 205 / 205 |
| `vm_p8` | 77 / 77 |
| `vm_subscript`, `vm_trycatch_probe`, `zz_incdec_probe` | all green |
| `v131_fixes`, `v126_features`, `v125_features`, `syntax_compat`, `salt_regression`, `statemachine_native` | all green |

## Upgrading

No configuration changes are required: `varpack` is on by default and costs nothing at runtime. To restore the
previous shape for a specific file, pass `--no-var-pack`. Everything else in this release is a bug fix with no
behavioural switch.

Still open: by-reference variadic closures; method callbacks (`[$o,'m']`) with reference parameters; nested
reference elements beyond 128 keys remain on the encrypted stack path.
