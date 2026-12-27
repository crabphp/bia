# Changelog

## 0.1.21 (2026-12-27)

- `/mcp disable <server>` disconnects a server and keeps it disabled across
  restarts. `/mcp enable <server>` connects it again. `/mcp` lists disabled
  servers alongside the ones in use.
- `/mcp remove <server>` shows the configuration file and asks before deleting
  the entry. Changes take effect immediately in the current conversation.
- Restarting or enabling one MCP server no longer retries other failed servers.

## 0.1.20 (2026-12-24)

- Claude is asked through Anthropic's own Messages API, not its
  OpenAI-compatible endpoint. The prompt is cached, which costs a tenth or
  less of sending it again; `/effort` works; Claude's thinking goes back to it
  between steps; a request it declines says why, or is answered by another
  Claude model. `'wire_api' => 'messages'` does the same for a proxy that
  speaks that API, and `'wire_api' => 'chat'` goes back.
- `web_search` works with Anthropic too.
- A model's own limits are asked of Anthropic: Haiku 4.5 takes 200,000 tokens,
  where Bia assumed a million.
- A session goes on under the system prompt it was begun with, and the model is
  told what changed since: a session resumed, or `/reload`, no longer makes the
  provider read the whole conversation again. This is for every provider.
- A conversation's first request waits up to five seconds for MCP servers still
  starting, so their tools do not come in the middle of it.
- `bia setup` offers `claude-sonnet-5-6` for Anthropic: the model it offered
  was retired in November.
- `/model` lists all of Anthropic's models, not the first twenty.
- Tokens and speed on the screen are counted once for providers that tell them
  more than once in an answer. `/usage` was right.

## 0.1.19 (2026-12-24)

- A command that prints a lot no longer ends a shared session: a guest is
  sent the end of its output as it runs, not all of it, and the result as
  before.
- A tool call the provider gives no id gets one of its own. Every step's
  calls had the same ones, so a long output saved in full was written over
  by a later one, and its note led to the wrong text. Outputs saved under an
  id a provider uses again are all kept too.
- On a Responses API provider that gives its items no id, each is sent back
  once, not twice.
- A Bia left open says when a newer one comes out, not only as it starts;
  GitHub is still asked once a day at most.

## 0.1.18 (2026-12-24)

- An MCP tool's text limits count characters, as JSON Schema has them, not
  bytes: Vietnamese, Chinese or emoji well inside a limit was refused as
  too long.
- An MCP tool's pattern with a `~` in it, or a `\u` escape, is read right:
  every value was refused. One PHP cannot read is left to the server.
- An empty object given to an MCP tool inside its arguments is sent as `{}`,
  not `[]`, which servers refuse.
- A folder that cannot be read no longer fails `search`, `list_files` and
  the files offered after `@`: the rest is given, with what was left out.

## 0.1.17 (2026-12-24)

- A message in a long session starts sooner: Bia reads the conversation
  from its latest compaction on, not from its start. A session of 2,000
  entries took 100 ms to read, and takes 13.
- A tool's result is no longer kept twice: its journal entry goes once the
  result is in the conversation. Those kept so far, a third of a large
  `bia.sqlite`, go a few at a time as Bia works; the file keeps its size,
  and the space is used for what comes next.
- `/resume` and `bia sessions` list sessions about three times faster.

## 0.1.16 (2026-12-24)

- A request the provider refuses as too long, again after the conversation
  was compacted for it, ends the turn: since 0.1.15 Bia compacted and tried
  again without end, each round a paid request.
- Tools called at once that each need a permission are asked about one after
  another. Their questions took each other's place, and the turn waited
  forever on the ones lost; in `bia --stdio`, until they timed out.
- A project's `.agents/bia.json` can make a permission stricter than yours,
  never looser: a repository could set back to `auto` what you had on `ask`
  or `deny`.
- Editing a file that is not UTF-8 no longer ends the turn after the file
  was changed.
- A summary is tried again after a failure that may pass, a 502 or a lost
  connection, as every other request is, instead of ending the turn.

## 0.1.15 (2026-12-09)

- Diary notes are kept to one short line, under 150 characters, with
  details in a project memory, so the last two days fit in the prompt
  whole instead of being cut.
- MCP OAuth validates discovery, authorization, token and registration
  URLs (requiring `https://` and blocking loopback/private IPs for
  remote servers), closes open callback sockets on exit, and compares
  `state` with `hash_equals()`.
- `config.php` temp files are created with `0600` permissions before
  rename, `bia.sqlite` enforces `0600`, `AuthStore` locks reads and
  writes with `flock`, `ConfigFile` tracks `{}` brace depth, and
  `/reload` invalidates opcache before requiring `config.php`.
- `apply_patch` rejects symlink mode (`120000`) patches and pins
  `git apply --directory` when the workspace is inside a parent git
  repository.
- SSE stream errors and `response.failed` events preserve 400 /
  context-overflow / 429 status instead of hardcoding 500, premature
  SSE EOF fails as a retryable stream error instead of persisting a
  truncated reply, and `Agent` resets its overflow-compaction retry
  flag on each turn.
- Fixed a subagent concurrency slot leak on cancellation, switched
  `SqliteStore` writes and migrations to `BEGIN IMMEDIATE`, tightened
  `/proc` lease checks, enforced `Shells::MOST` on handover, and wired
  steering shell-backgrounding into `bia --stdio` (`Headless`).

## 0.1.14 (2026-12-06)

- Text pasted with line breaks where the terminal does not bracket the
  paste (`tmux send-keys`, a program typing for you) is one message: each
  line was sent as it came. An Enter at its very end still sends it.

## 0.1.13 (2026-12-05)

- `bia --stdio` asks the model's questions, and a tool's permission, of
  the program driving it: they were skipped, and every permission
  declined, unseen.
- Listing models (`bia models`, `/model`) sends each provider its own key
  alone, given or from its own variable: the model's key, set for another
  provider, went to every provider's address.
- A plugin's command run through `bia --stdio` ends with `idle`, and its
  notes come out as `note`, for the user, apart from Bia's own `notice`.
- `bia setup` takes Enter for a local server that needs no key: it was
  offered, then refused.
- `telegram.token` is no longer one of Bia's secrets: biabot keeps its
  settings under `biabot`. (0.1.12 said the token was kept out of command
  output; Bia's secrets are kept out of the environment of the commands it
  runs, not out of what they print.)

## 0.1.12 (2026-12-05)

- `bia setup` asks for the model in a few questions, a provider (OpenAI,
  Anthropic, OpenRouter, or any OpenAI-compatible server), its key, typed
  unseen, and a model, keeps them in your config, and checks the model
  answers. One that already answers is kept unless you say otherwise.
- `bia --stdio` holds a conversation for another program to drive, as a
  chat gateway or an editor: JSON lines in (`message`, `answer`, `cancel`),
  the `--json` events out with `ready`, `question`, `stopped`, `error` and
  `idle`. A message may carry images, by their paths. It is the terminal's conversation without the screen: plugins,
  MCP servers, memory, subagents, naming, and messages that steer a turn.
- `bia models` lists every model of your providers, as `/model` does;
  `--json` adds the model in use, its effort and the efforts there are.
- `--mcp-config FILE` gives Bia more MCP servers for one run, in
  `mcp.json`'s format, as a gateway gives it tools of its own.
- One Bia at a time works on a session. Another that continues it
  meanwhile, from a terminal or a gateway, is told it is in use rather
  than interleaving with it; a crashed Bia's hold is taken over.
- `telegram.token` in your config is kept out of command output, as model
  keys are.
- `web_search` on a Responses API provider (or `model.web_search`) lets the
  model search the web and open pages itself, with the provider's own
  search: no key, no tool of Bia's. Its searches and pages show among the
  reads, and count in a turn's summary.

## 0.1.11 (2026-11-26)

- A command still running two seconds after you steer Bia goes on in the
  background instead of holding your message until it ends or times out;
  one that ends within those seconds still gives its result whole. The
  model is told its shell number and reads or stops it with `shell_output`.
  Ctrl-B moves a running command to the background at once, with nothing
  typed; Ctrl-Enter sends what you typed and what waits now (Bia asks the
  terminal for xterm's `modifyOtherKeys` to tell it from Enter; where it
  cannot, Enter on an empty input does the same).
- Commands in the background are shown: a dim row above the status line
  while any run, `/shells` to list them, `/shells stop [number]` to stop.
- Inline mode wraps long lines at a word inside the margins, as fullscreen
  does, instead of leaving the terminal to break them mid-word.

## 0.1.10 (2026-11-21)

- Dropped `innis/nostr-core` and the `gmp`, `intl`, and `sodium` PHP
  extension requirements for session sharing. Sharing now uses PHP's
  built-in `openssl` (`chacha20`, `chacha20-poly1305`) and `hash` extensions
  plus a self-contained pure-PHP `secp256k1` implementation, staying
  wire-compatible with `0.1.9` while shrinking `bia.phar` from ~6 MB back to
  ~2 MB and the standalone binaries from ~22 MB back to ~6 MB.

## 0.1.9 (2026-11-21)

- Remote session sharing over encrypted Nostr relays: `/share` prints a
  12-character invite code with `bia join <code>` and `/join <code>`, asks
  for a nickname once, and opens an Allow/Deny approval picker on the host
  (defaulting to Deny). Approved guests see the last 40 entries, live output,
  and edit diffs, and can steer the host's agent without needing a model API
  key. `/share status` shows relay and fingerprint details; `/share stop`
  revokes access and cancels any active guest-origin turn or prompt.
- `bia join <code> [relay-url ...]` opens Bia directly into the join flow
  without starting local MCP servers or `.mcp.json` prompts.
- Terminal tab and window titles now show the session name once generated
  (and restore the previous title on exit).
- Retries on timed-out model requests (idle/connect timeouts, HTTP 408/504)
  are capped at 2 attempts instead of looping up to 22 times after tool
  calls. Invested-turn patience now counts failed request duration as well
  as backoff sleeps, and retry notices show the specific network failure
  reason instead of a generic "connection failed".

## 0.1.8 (2026-11-13)

- Interactive sessions get a short, agent-written name after the first
  meaningful completed exchange, in the background without holding input.
  Greetings stay untitled; once chosen, a name stays put. Naming uses the
  configured model and fallbacks, counted in `/usage`, and fails quietly.
- `bia sessions` and `/resume` show an untitled label until a name is
  written, rather than the first chat message. Existing sessions and forks
  get their own name when next answered interactively; one-shot and piped
  runs do not wait for naming.
- Recap text and its `Next:` line are dim italics, for `/recap`, automatic
  idle recaps and recaps shown on resume. The heading stays dim without
  italics; `NO_COLOR` leaves everything plain.

## 0.1.7 (2026-11-11)

- Readable on a light terminal: Bia asks the terminal for its background,
  and on a light one shades your messages light grey with black text, and
  a diff's lines light green and light red.

## 0.1.6 (2026-11-10)

- The footer is drawn on macOS again: a frame larger than the terminal's
  buffer was cut short, and the rest of it, the footer with it, dropped.
  Bia now waits for the terminal to take it.

## 0.1.5 (2026-11-10)

- Plugins: extend Bia itself from `~/.bia/plugins/<name>/`, a folder with
  any of a `plugin.php` (slash commands, tools run inside Bia, and listeners
  to turns and tool calls), `skills/` and an `mcp.json`. Ask Bia for one
  ("add a /standup command"): it writes the plugin, with its own
  `bia-plugin` skill to go by. `bia plugin add <git-url or folder>`, `bia
  plugin rm`, `bia plugin update` and `bia plugin list` manage them, and
  `/plugins` shows what each adds. A project never brings one.
- A plugin written or changed during a conversation is loaded by itself,
  at the turn's next step: Bia can write a tool and call it in the same
  turn. A plugin runs commands with `$bia->run()`, which does not hold Bia
  and stops with Esc.

## 0.1.4 (2026-11-10)

- No agent turn limit: long tasks no longer stop after 100 model/tool steps.
  Fresh and resumed turns keep working until the model finishes, you stop
  them, or an error ends the turn. Cancellation, request timeouts and
  repeated-call warnings still apply.
- Memory: Bia keeps a diary, a page a day, and standing facts about you,
  shared by every project, and each project's own memories, as plain files
  under `~/.bia`; it reads the latest of them at the start of a session
  and the rest when needed. `/memory` lists them; `memory.enabled` turns
  it off.
- A rule you lay down ("always …", "never …", "you must …") is written into
  the project's `AGENTS.md`, and followed from then on.
- Crab is installed from Packagist: a source checkout no longer needs the
  framework beside it.

## 0.1.3 (2026-11-10)

- Commands run in the user's own shell (`$SHELL`, bash or zsh) with their
  aliases and functions, as at their prompt: `ssh.work` from `~/.zshrc`
  works. They are taken once a session (and again by `/reload`) from an
  interactive shell, which sees `BIA=1`, not read on every call.
- Tool calls are journaled before they run and once their result is saved:
  a session cut off by a crash resumes with a finished call's saved result,
  or tells the model a call that was running may have had side effects.

## 0.1.2 (2026-11-09)

- One line installs Bia: `curl -fsSL
  https://raw.githubusercontent.com/crabphp/bia/main/install.sh | sh` finds
  the system's build, checks it against `SHA256SUMS`, and says if its folder
  is not on PATH.
- A stream that fails midway is tried again: any answer text already shown
  is closed under a notice and the answer starts over. Before, one mid-stream
  failure ended the turn.
- A turn with tool results behind it keeps trying a failing provider for up
  to five minutes at the last delay, rather than losing that work after
  31 seconds of tries.
- A turn whose request still failed is picked back up with Enter on an empty
  input: the model is asked again where it left off, nothing joins the
  conversation.
- The user's message is one shaded row a line, with no padding.
- MCP upload tools receive attached images directly, and invalid MCP arguments
  are reported before a server request.
- Responses function tools explicitly preserve optional MCP fields.
- Providers may select the OpenAI Responses wire format with `wire_api`;
  tdaproxy is configured that way in the user's global config.
- Responses tool turns preserve and replay completed output items, including
  encrypted reasoning, so reasoning models can continue after tool calls.
- Responses requests use stateless mode and accept wrapped JSON responses and
  custom `chat/completions` endpoint prefixes.

## 0.1.1 (2026-11-06)

- **`/model` and `/effort` while Bia works,** no longer refused as busy:
  the turn running ends on the model it started with, and the choice
  takes effect from the next message, as its note says.
- **`bia update`** installs the latest release, for the binary and
  `bia.phar`: downloaded, checked against its `SHA256SUMS` and run once
  before it replaces the old one. A conversation says when one is out,
  asking GitHub in the background at most once a day, never making Bia
  wait; `update.check => false` turns that off. A Bia whose file another
  replaced as it ran stops with a message to start it again, rather than
  fail in a confusing way. 0.1.0 has no `bia update`: install it once more
  with the README's line, and from then on `bia update` does.

## 0.1.0 (2026-11-06)

- **Bia as one file, with PHP inside,** for Linux and macOS on x86_64 and
  arm64: each release has it, built by static-php-cli with only the
  extensions Bia calls. 14 MB, it starts in about 17 ms and needs no PHP
  installed. `bia.phar` is there too, for a PHP 8.4 of your own. A release
  is a tag; the release workflow tests, builds and publishes it.
- Reasoning effort goes up to `max`, in `--effort`, `/effort` and the config.
- `crabphp/framework` is required at `^0.6`, from Packagist, rather than any
  development checkout.
- On PHP 8.5, text other than ASCII no longer prints a deprecation notice.
- `/reload` reads the config, instructions and MCP servers again in place,
  rather than restarting Bia: the screen stays, background commands go on,
  and it no longer needs `pcntl`. A config with an error leaves everything as
  it was. New Bia code takes quitting and `bia resume`.
- On macOS a command stopped or timed out takes what it started with it, as
  on Linux: its process group is made with perl, as there is no `setsid`.
- On Windows Bia says to run it in WSL rather than failing on its way in.
- Bia keeps all its files in `~/.bia` (or `$BIA_HOME`): config.php,
  AGENTS.md, mcp.json, the sessions' database and the cache, not across
  `~/.config`, `~/.local/state` and `~/.cache`.
- While the model thinks, the spinner says so in beer words, as Claude Code
  has its verbs: Drinking, Brewing, Fermenting… a new one every ten seconds.
- `/stats` shows live drawing, model speed, token and memory figures at the
  top right.
- Ctrl-C clears what is typed first, even while Bia works; on an empty input
  it stops the turn.
- The banner's cat is drawn in pixels, amber like the working beer.
- A 501 or 505 from the model's server is not retried.
- **A terminal UI for conversations,** inline like Pi's: output scrolls, and
  the live lines at the bottom hold a spinner with what Bia is doing and for
  how long, the input, menus and a status line (workspace, git branch, model,
  context used). Drawn at most once a frame and only when changed; on screen
  in about 85 ms.
  - Multi-line input with history kept across runs, word moves and paste.
  - Type while Bia works: Enter queues the message. Esc or Ctrl-C stops the
    turn.
  - `/model` picks from every keyed provider's models, listed at once and
    fuzzy-filtered; `/model provider/name` switches directly. The session
    goes on with the new model.
  - `/new`, `/compact`, `/clear`, `/help`, `/exit`, `/quit`; `/` and `@`
    open completion menus of commands and workspace files.
  - A tool whose permission is `ask` asks in a Yes/No picker.
- **Resuming:** `/resume` picks one of this folder's sessions, titled by its
  first prompt, with when it was last used; `/resume <id>` and
  `bia resume <id>` take the start of an id; `bia resume` without one opens
  the picker. Resuming replays the end of the conversation. Leaving a
  session with messages prints `bia resume <id>`, in every mode.
- A conversation's session is created by its first message, so starting and
  leaving Bia no longer leaves empty sessions; `bia sessions` lists only
  sessions with entries, with their first prompt.
- `SessionStore::list()` takes a workspace and returns each session's title;
  `SessionStore::resolve()` finds a session by the start of its id.
- `Bia\Tui`: the kit it is built from (terminal, keys, live region, editor,
  select list, spinner, fuzzy matching, theme), on Crab's event loop alone.
- One-shot runs print the model next to the session id.
- `bia init --global` creates `~/.config/bia/config.php` (mode 0600) listing
  every setting at its default, commented out. It fills a missing or blank
  file and never overwrites one with content.
- A blank global config file no longer stops Bia from starting.
- **Providers:** set a model server up once under `providers` and pick any
  of its models as `provider/model` (`--model cliproxyapi/claude-sonnet-4-6`).
  `openai`, `anthropic` and `cliproxyapi` are built in. A provider sets any
  `model` setting; `models.<name>` overrides it for one model. Its key is
  `api_key`, pasted in or read with `env()`; without one, `<NAME>_API_KEY` is
  read. Explicit `--base-url`, `--api-key` and `BIA_*` variables still win.
- A key set in `config.php` is no longer replaced by `<PROVIDER>_API_KEY`;
  that variable is only a fallback now. `BIA_API_KEY` still overrides.
- `bia doctor` shows the model and the providers it knows.
- A missing API key's error names the model and provider Bia resolved, the
  variables it read and where to set the key.
- `bia config` showed `compaction.reserve_tokens` and `keep_tokens` as
  `[configured]`; only key, secret, password and token settings are hidden now.

## 0.1.0-beta.2 (2026-11-01)

Fixes found by the first runs against a real provider (gpt-6-astra and
gpt-6-sol through tdaproxy):

- **A tool without parameters broke every request.** `git_diff`'s empty
  `properties` was sent as a JSON list, which OpenAI-style APIs refuse; empty
  schema objects are now sent as `{}`.
- **An empty `path` is the workspace** for `list_files` and `search`; models
  often send optional arguments as `""`.
- **Leaving a conversation exits 0,** even after a cancelled turn.

## 0.1.0-beta.1 (2026-11-01)

The first beta: a terminal coding agent for any OpenAI-compatible Chat
Completions API.

- **Tools:** `read_file` (paged, 2000 lines / 50 KB), `list_files`, `search`,
  `edit` (exact text replacement, several edits per call, tolerant of
  typographic characters and trailing spaces), `write_file`, `apply_patch`,
  `shell` and `git_diff`, with full permission by default. Read-only calls
  run concurrently; commands run on Crab's event loop in their own process
  group, cancellable with Ctrl-C.
- **Project instructions:** `AGENTS.md` / `CLAUDE.md` from the repository
  root down to the working directory, and `~/.config/bia/AGENTS.md`.
- **Sessions:** an append-only SQLite log in no provider's format, with
  `resume`, `fork` and `export`. Sessions from earlier development builds are
  migrated on first use.
- **Compaction:** automatic before the context window fills, `/compact` on
  demand, and a retry after a provider's context-length error.
- **Long output:** cut to its first and last lines for the model, saved in
  full for `read_file`.
- **Configuration:** your `~/.config/bia/config.php`, and a project's
  `.bia/config.json`, read as data and limited to safe keys.
- **Errors:** a provider's own error message is shown; a failed turn keeps
  the conversation open.
