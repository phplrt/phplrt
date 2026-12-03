---
name: pp2-grammar
description: Reads, maintains and migrates legacy phplrt PP2 grammar files (`.pp2`) - token and skip declarations with `state:` prefixes and `-> state` transitions, rule separators `:`, `=`, `::=`, the `#` kept-rule marker, code and class-name reducers, quoted inline regex tokens, quantifiers, `%pragma root`, `%include` - and converts them to PP3 with a construct-by-construct mapping and a verification procedure that proves the migrated grammar compiles to the same parser. Use when a project has `.pp2` files, when a grammar fails after being renamed from `.pp2` to `.pp3`, when porting a phplrt 3.x grammar, when `-> \App\Node` class reducers, `$file`/`$state` reducer variables or `"\-"` inline patterns appear, or when an old Hoa `.pp` file is rejected as unsupported.
---

# PP2 grammars (legacy) and migrating them to PP3

`.pp2` is the grammar format phplrt 3.x read. phplrt 4 still reads it through `phplrt/compiler`, chosen **by the file extension**: `.pp2` -> PP2, `.pp3` (or anything else, or an in-memory source) -> PP3, `.pp` (Hoa) -> `UnsupportedFormatException`. The format is frozen: nothing new is added to it. Write new grammars in PP3.

Sibling skills: `pp3-grammar` (the target language - read it for anything beyond the mapping below), `phplrt-compiler` (CLI, generation, error messages), `phplrt-lexer` (what token order and states mean at runtime).

## When to use

- A repository contains `*.pp2` files - reading, fixing or extending them.
- Migrating a `.pp2` grammar to `.pp3` (recommended when touching it substantially).
- A grammar stopped compiling after a rename to `.pp3`: `unexpected "->"`, rule separators, quotes behaving differently.
- An old `.pp` file is rejected - see "Hoa `.pp` files" below.

## PP2 syntax, complete

```pp2
/* block comment */      // line comment (also allowed after a declaration)

%skip  T_WHITESPACE  \s++                 // name + PCRE, no delimiters, no literal spaces
%token T_NUMBER      \d++
%token T_QUOTE       "        -> string   // switch to state "string"
%token string:T_TEXT [^"]++               // token of state "string"
%token string:T_END  "        -> default  // back to the initial state
%token T_PLUS        \+
%token T_PAREN_OPEN  \(
%token T_PAREN_CLOSE \)
%token T_NAME        [a-z]++

%pragma root Expression                   // the ONLY pragma PP2 accepts
// %include lexemes                       // relative to this file; extension optional

Expression : Term() (::T_PLUS:: Term())* ;          // separator ":"
Term       = <T_NUMBER> | Group() | Pair()          // "=" also works; ";" optional
Group     ::= ::T_PAREN_OPEN:: Expression() ::T_PAREN_CLOSE:: ;   // "::=" also works

#Pair -> { return new \App\Ast\Pair($ctx, $children); }   // "#" = kept rule
  : <T_NAME> "=" Value() ;                                  // "=" here is an inline REGEX token

Value : Number() | <T_QUOTE> ;

Number -> \App\Ast\NumberNode : <T_NUMBER> ;        // class reducer
```

(Compiles as written; parses `1 + (2 + a = 3) + b = "x"` once `App\Ast\Pair` and `App\Ast\NumberNode` exist.)

| Construct | Meaning |
|---|---|
| `%token [state:]NAME pattern [-> next]` | Token; `next` is a state name or `default`. Declaration ends at the line break. |
| `%skip ...` | Same, on the Hidden channel (never reaches the parser). |
| `%pragma root Rule` | Start rule. Default: the first rule declared (across `%include`s, in reading order). |
| `%include path` | Declarations land exactly where the include is written (matters for token order). Read once even if included several times. A `.pp2` may include `.pp3` and vice versa. |
| `Name : body ;` / `Name = body` / `Name ::= body` | Rule; the three separators are equivalent; `;` optional. |
| `#Name` | Kept rule: survives optimization, its id becomes a constant of the generated parser and an entry point (`withInitial`). Builds **no** node of its own. |
| `-> { php }` | Code reducer, compiled into a method of the generated parser. |
| `-> \Fqcn` | Class reducer = `return new \Fqcn($ctx, $children);` |
| `<T_X>` / `::T_X::` | Token kept in the result / read and discarded. |
| `Rule()` | Rule reference (may be declared later or in another file). |
| `"regex"` | Inline token: a **regular expression**, always discarded; `\"` for a quote. |
| `a \| b`, `( ... )` | Ordered choice (first match wins), grouping. |
| `?` `*` `+` `{n}` `{n,m}` `{n,}` `{,m}` | Quantifiers. |

Reducer variables: `$ctx` (`\Phplrt\Parser\Context`), `$children`, plus the shortcuts the compiler declares when used: `$source`, `$content`, `$begin`/`$offset`, `$length`, `$end`, `$rule` (an `int`). What reducers receive and return is the same in both formats - see `pp3-grammar`.

PP2 has **no** predicates (`&`, `!`), adjacency (`~`), `@error` annotations, `%fragment`, `%lexer` external lexers, token channels/actions, `*:` shared tokens, `/regex/` or literal-text inline tokens, and no pragma other than `root`.

## Gotchas when maintaining a `.pp2`

- **Inline `"..."` is a regex, appended after all declared tokens.** If a declared token has the same pattern (`%token T_COMMA ,` plus `","` in a rule) the build fails with `The /,/ token definition recognizes the same fragment as the /,/ (T_COMMA) one declared before it`. Use `::T_COMMA::`. If an earlier token merely *overlaps* (an identifier pattern before inline `"true"`), the inline token silently never matches - declare keywords as named tokens above the identifier instead.
- **Token order is first-match, not longest-match.** `\*\*` must be declared above `\*`, `true` above `[a-z]+`.
- **Class reducers are always global and unchecked.** `-> Foo` becomes `new \Foo(...)` - not resolved against the namespace or `--use` imports - and a missing class only fails when that rule is reduced. Always write the fully qualified name; its constructor must accept `($ctx, $children)`.
- **States nest, they do not jump.** A token may enter a named state from the initial one and return with `-> default`; `one -> two` throws `UnsupportedTransitionException`. A `%skip` token cannot enter a state at all (`... is hidden, so it cannot hand the reading over ...`); PP2 has no fix for that - migrate to PP3 and use a channel.
- **Pragmas other than `root` throw** `Unrecognized pragma "..."` (old `lexer.unicode`, error-level pragmas, etc.). Configure PCRE modifiers or passes in PHP via `$compiler->lexer` / `$compiler->parser`, or migrate to PP3 where `%pragma lexer.pcre.*` / `parser.*` exist.
- **`$file` and `$state` no longer exist** in reducers; they are undefined-variable warnings and `null` at runtime, not compile errors. Use `$source` and `$rule`.
- **Left recursion is rejected at build time** (`... is left recursive: A -> (...) -> A`). Rewrite `A : A() x | y` as `A : y x*`.
- **A pattern cannot contain a literal space**: `\x20` or `\s`.

## Migrating to PP3

| PP2 | PP3 | Note |
|---|---|---|
| file `x.pp2` | file `x.pp3` | Same compiler, same CLI. Update `%include` targets that name `.pp2` explicitly. |
| `%token NAME pat -> state` | `%token NAME pat -> state(state)` | |
| `%token s:NAME pat -> default` | `%token s:NAME pat -> exit()` | |
| `%skip NAME pat -> state` | `%token NAME pat -> channel(c), state(state)` | Rejected in both formats as `%skip`; PP3 can express it with a custom channel. |
| `Name = body` / `Name ::= body` | `Name : body` | `:` is the only separator in PP3. |
| `#Name` | `#Name` | Unchanged - same semantics in both formats. |
| `-> { code }` | `-> { code }` | Unchanged; same variables. |
| `-> \App\Node` | `-> { return new \App\Node($ctx, $children); }` | No class-reducer shorthand in PP3. With `--use App\Node` you may write `new Node(...)` (generated parsers only). |
| `"\+"` (inline regex) | `"+"` (literal text) or `/\+/` (regex) | **Silent change**: in PP3 `"\+"` reads the two characters `\+`. Check every quoted inline token. |
| `"a\|b"` (regex choice) | `/a\|b/` | |
| `"\""` | `"\""` or `/"/` | |
| `%pragma root X` | `%pragma root X` | PP3 adds `lexer.pcre.*`, `lexer.*`/`parser.*` pass pragmas. |
| `<T>`, `::T::`, `Rule()`, `\|`, `()`, quantifiers, `%include`, comments | identical | |

Constructs with no direct equivalent: the class-reducer shorthand (write the code), and the `=` / `::=` separators (pure syntax). Nothing a valid PP2 grammar can express is lost.

### Migration procedure (verifiable)

1. Copy, do not rename yet: `cp grammar.pp2 grammar.pp3`.
2. Apply the table. Search the file for `-> ` on `%token`/`%skip` lines, for `::=` and ` = ` separators, for `-> \` class reducers, and for every `"..."` inside rule bodies.
3. `vendor/bin/phplrt check grammar.pp3 -v` - must be valid, and the `-v` numbers (Reducers, Rules, Tokens, Entrypoints) must match `vendor/bin/phplrt check grammar.pp2 -v`.
4. Prove equivalence: generate both with identical options and compare everything below the version header.

   ```bash
   php vendor/bin/phplrt compile grammar.pp2 /tmp/old.php --class P --php 8.1
   php vendor/bin/phplrt compile grammar.pp3 /tmp/new.php --class P --php 8.1
   diff <(sed 1,6d /tmp/old.php) <(sed 1,6d /tmp/new.php) && echo EQUIVALENT
   ```

   No diff means the two grammars compile to the same lexer, rule table and reducers. A class reducer migrated to the equivalent code block diffs as identical too, because PP2 compiles it into exactly that code. Expected differences are only the intentional ones: an inline regex rewritten as literal text (`"\="` -> `"="`) changes just its entry in `PARSER_EXPECTATIONS` (`'/\\=/'` vs `'"="'`, i.e. how error messages name it); a `%skip` moved to a channel changes the lexer arguments.
5. Run the project's parser tests, delete the `.pp2`, update composer scripts / CI paths to the new file, regenerate the committed parser (`phplrt-compiler`).

### Example

```pp2
%skip  T_WS     \s++
%token T_QUOTE  "     -> string
%token string:T_TEXT  [^"]++
%token string:T_END   "     -> default
%token T_NAME   [a-z]++

Pair ::= <T_NAME> "\=" Str() ;
#Str -> \App\Ast\Str : <T_QUOTE> ;
```

```pp3
%skip  T_WS     \s++
%token T_QUOTE  "     -> state(string)
%token string:T_TEXT  [^"]++
%token string:T_END   "     -> exit()
%token T_NAME   [a-z]++

Pair : <T_NAME> "=" Str() ;
#Str -> { return new \App\Ast\Str($ctx, $children); } : <T_QUOTE> ;
```

## Hoa `.pp` files

`.pp` is not read at all (`Grammar files written in the "pp" format are not supported`). PP2 descends from it, so start from the PP2 rules above and write the result directly as `.pp3`. Do not assume Hoa semantics: in phplrt `#Name` only marks a kept rule and builds no node - results come from reducers (`-> { ... }`), and Hoa-specific pragmas and node-building syntax have no phplrt equivalent.

## Checklist

- `phplrt check <file> -v` passes for the `.pp3` and its numbers match the `.pp2`.
- The generated code of both versions is identical below the header (or every difference is intended).
- No quoted inline token in the `.pp3` still contains a regex escape or metacharacter it relied on.
- No `$file` / `$state` in reducers; class reducers are fully qualified code blocks.
- Composer scripts, CI and `%include`s point at the `.pp3`; the committed parser is regenerated.
