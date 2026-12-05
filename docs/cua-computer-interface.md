---
title: "Cua Driver — computer interface: MCP tools for Windows, Linux and macOS"
source: https://cua.ai/docs/cua-driver/reference/mcp-tools
fetched: 2026-12-05
sources:
  - https://cua.ai/docs/cua-driver/concepts/how-cua-driver-works
  - https://cua.ai/docs/cua-driver/concepts/platform-support
  - https://cua.ai/docs/cua-driver/reference/mcp-tools
  - https://cua.ai/docs/cua-driver/reference/mcp-tools/apps-windows-and-screen
  - https://cua.ai/docs/cua-driver/reference/mcp-tools/click-and-type
  - https://cua.ai/docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser
---

> Источник: <https://cua.ai/docs/cua-driver/reference/mcp-tools>

Сборник страниц документации Cua Driver (trycua/cua): как устроен драйвер, поддержка платформ и справка по инструментам MCP (скриншот, окна, клики, ввод, клавиши, прокрутка, перетаскивание, дерево доступности). Страницы сохранены целиком (markdown-версии сайта, суффикс `.md`). Страница справки «Batch, recording and settings» не сохранена: <https://cua.ai/docs/cua-driver/reference/mcp-tools/batch-recording-and-settings>.

---

<!-- page 1 -->

**Страница 1. How Cua Driver works** — <https://cua.ai/docs/cua-driver/concepts/how-cua-driver-works>

# How Cua Driver works

Observation, targets, the background-first action ladder, verification, choosing an integration, who owns the runtime, and the optional perception extension.

> Agent discovery: use [the Cua documentation index](https://cua.ai/docs/llms.txt) to find related pages and their Markdown URLs.





Cua Driver is the UI layer of a computer-use agent. The harness runs the model
and the loop; Cua Driver turns each proposed step into an observation or an
action on a real desktop, and reports what happened.

```text output
model -> agent harness -> Cua Driver (MCP, CLI, or SDK) -> OS accessibility + input -> apps
```

## Observe: tree and pixels together

`get_window_state(pid, window_id)` returns the window's accessibility tree and
a screenshot in one call. The tree says what is actionable (roles, labels, an
`element_token` per element); the screenshot says which
one, and shows what the tree omits or gets wrong. Pass
`include_screenshot: false` to skip the image when you only need to re-index.
`get_desktop_state` captures the whole primary display.

When neither the tree nor typed browser state exposes the target, the optional
[perception extension](#the-optional-perception-extension) can parse that same
screenshot into labelled regions.

## Act: one exact target per call

Every input tool (`click`, `type_text`, `press_key`, `hotkey`, `scroll`,
`drag`, `move_cursor`) names its target:

| Target | Coordinates | Delivery |
| --- | --- | --- |
| `{kind: "window", pid, window_id}` | Elements from that window's snapshot, or pixels in its screenshot | `background` (default) or `foreground` |
| `{kind: "desktop", display_id: "primary"}` | Screen pixels from `get_desktop_state` | Foreground only |

The target is chosen per call; nothing is locked into a session. A malformed or
ambiguous target fails before anything is sent.

## The action ladder

Background delivery means the driver does not raise the window, move the real
pointer, or switch the frontmost app. The agent gets its own cursor overlay.

1. **Element, background.** Act by `element_token`: UI
   Automation Invoke on Windows, `AXPerformAction` on macOS, AT-SPI actions on
   Linux. This is the only rung the driver can verify itself.
2. **Pixel, background.** Act by `x, y` read from the same screenshot. For
   keyboard tools, `x, y` first clicks to give the field renderer focus, which
   is how to type into Chromium and Electron inputs.
3. **Page.** For browser tabs, switch to the [browser tools](</docs/cua-driver/guides/browsers>),
   which act on the DOM over CDP without focus.
4. **Foreground.** Retry only that action with `delivery_mode: "foreground"`:
   the window is raised, the input lands, and the previous app is restored.
   Needed for games, canvas apps such as Blender, and focus-polling apps.

Each response says whether to climb:

| Field | Values |
| --- | --- |
| `effect` | `confirmed` (read back through accessibility), `unverifiable`, `suspected_noop`, `partial`, `refused` |
| `escalation` | `{recommended: "px" \| "page" \| "foreground", reason}` when a next rung exists |
| `verified` | `true` only for accessibility read-back |

A delivered event is not an applied change: Electron, Catalyst, and web
content can echo a write they did not apply, so the driver reports those as
`unverifiable` and recommends the next rung. After anything short of
`confirmed`, observe again and check. Refusals carry a `code` and a recovery
hint; `stale_element_token` means snapshot again, not that the element route is
broken.

## Platform mechanisms

| | Semantic route | Background input and capture | Main limit |
| --- | --- | --- | --- |
| macOS | Accessibility API | Scoped CoreGraphics and SkyLight events; ScreenCaptureKit per window | Off-Space SwiftUI windows lose their tree; needs TCC grants |
| Windows | UI Automation | Window messages to the target HWND | The daemon must run in the interactive session, not Session 0 |
| Linux X11 | AT-SPI | Window-addressed X11 input and capture | Some toolkits reject synthetic background events |
| Linux Wayland | AT-SPI | Compositor-specific; no general raw input to other windows | Raw background keys refuse; use AT-SPI, XWayland, or foreground |

On Wayland, knowing where a window is does not change which window the
compositor's seat sends input to, so the driver refuses rather than risk typing
into the wrong app. A structured `background_unavailable` is part of the
contract, not a failure to hide.

## Choose an integration

Pick by who owns the runtime: the process that holds the OS permissions,
sessions and browser connections.

| You are building                                    | Use                                                                          | Runtime owner                                        |
| --------------------------------------------------- | ---------------------------------------------------------------------------- | ---------------------------------------------------- |
| An agent or harness (Claude Code, Codex, Cursor, …) | [MCP](</docs/cua-driver/guides/connect-your-agent>): `cua-driver mcp`               | The MCP process; on macOS, the `CuaDriver.app` daemon |
| An agent that can only run shell commands           | [CLI](</docs/cua-driver/reference/cli>): `cua-driver call <tool>`                   | The `cua-driver serve` daemon                        |
| An app with built-in computer use                   | [SDK](</docs/cua-driver/guides/use-the-sdk>): `CuaDriver.create()`                  | On macOS, the `CuaDriver.app` daemon; elsewhere your app process |
| A signed desktop app that serves an external agent  | [App-hosted service](</docs/cua-driver/guides/use-the-sdk#expose-mcp-from-a-desktop-app>) | The permission-owning desktop app               |
| Several clients sharing one desktop                 | `cua-driver serve --socket <path>` plus `cua-driver mcp --socket <path>`     | The daemon                                           |

Inside a [Cua Sandbox](</docs/cua-sdk>) you do not install Cua Driver: the sandbox's
guest service bundles its tools.

## Processes and sessions

The runtime owns permissions, sessions, element caches, recordings, and browser
connections. Where it lives depends on how you connect:

| Entry point | Runtime |
| --- | --- |
| `CuaDriver.create()` | Inside your process |
| `create_private_worker()` | A supervised child over inherited pipes |
| `cua-driver mcp` on Windows and Linux | The MCP process itself (exits on stdin EOF) |
| `cua-driver mcp` on macOS | Proxies to the `CuaDriver.app` daemon (`--direct` to own it instead) |
| `cua-driver serve` + `mcp --socket` / `call` / `connect()` | A long-lived daemon |

The daemon exists for identity. On macOS, Accessibility and Screen Recording
grants belong to `CuaDriver.app` (`com.trycua.driver`), not to whatever
terminal spawned a `cua-driver` process. On Windows, an SSH process in Session
0 cannot see the desktop, so a daemon in the user's session does the work.

Each MCP connection or SDK runtime gets one implicit session, reused by
unnamed calls and cleaned up when the connection closes, on `end_session`, or
after five idle minutes. After idle expiry, the next unnamed call starts a new
implicit session, and element tokens and snapshots from the ended one stay
invalid, so observe again before acting. An ended named session refuses calls
with `session_ended` until `start_session` restarts it. While another live
connection holds a label, calls on it from this connection are refused with
`session_owned_by_other_transport`, which names the holder's transport in
`owner_transport`. Once the connection
that held a label closes, another connection's next call starts a fresh session
under that label, unless the label was ended with `end_session`; then any
connection may restart it with `start_session`. Pass a `session` label on each call for a readable
name and a cursor badge; the label is not a credential. One-shot
`cua-driver call` commands each get a disposable session. All sessions still
share one screen, keyboard, and focus, and native input is admitted one action
at a time.

The optional HTTP MCP listener is off unless `CUA_DRIVER_RS_MCP_HTTP_PORT` is
set, and then requires `CUA_DRIVER_RS_MCP_HTTP_TOKEN` (32 to 4096 characters,
sent as a bearer token). Windows named pipes accept only the daemon owner's
user.

## Permissions sit below every transport

CLI, MCP, SDK, and daemon calls all pass the same authorization check inside
the runtime. The launcher fixes the mode, manifest, and grants at startup; an
agent cannot widen them. See [Set permissions](</docs/cua-driver/guides/permissions>).

## The optional perception extension

Canvas apps, custom-drawn views, games, remote desktops, and some web pages
have no useful accessibility tree or page structure, so an agent has nothing to
address by role or label. The optional `cua-perception` extension gives those
screens a structure: it parses one screenshot into labelled regions (text,
icons, controls) on your own machine, without sending the screenshot to a
remote model. Cua Driver then acts on exactly the region the agent chose.

It never replaces the tree and never captures on its own. Without it installed,
`parse_visual_regions` returns `not_installed`, and agents continue with the
accessibility tree or page structure. To run the loop step by step, see
[Parse visual regions](</docs/cua-driver/guides/visual-regions>).

### Every action is bound to one screenshot

A region only means something on the screen it was found on, so Cua Driver ties
each perception-based action to its capture:

| Situation | Result |
| --- | --- |
| The click carries the `capture_id` of the screenshot the region came from | Delivered |
| The same capture is reused for another action | Refused with `capture_not_found` |
| The capture is older than 60 seconds | Refused with `capture_expired` |

Agents receive region bounds and text, never screenshot bytes, and Cua Driver
keeps the authority to capture and to act. A stale or reused screen is refused
instead of guessed at.

### What it contains

Each release packs local models and a CPU runtime, so parsing needs no GPU and
no network access.

| Component | Role | License |
| --- | --- | --- |
| OmniParser icon detector | Finds icons and controls | AGPL-3.0-only |
| PP-OCR detector and recognizer | Finds and reads on-screen text | Apache-2.0 |
| ONNX Runtime (CPU) | Runs the models locally | Shipped with its own notices |

Releases are published as `cua-perception-v<version>` GitHub releases for macOS
arm64, Linux x64, and Windows x64. Each target has a signed catalog, the
archive, an SBOM, provenance, a runtime contract, and an install check, plus
one `SHA256SUMS`. Cua Driver verifies the signed catalog before it installs
anything, and a verified install reports `publisher-verified`.



**Warning: License precautions**


The extension is not MIT licensed. Its OmniParser icon detector is AGPL-3.0-only, and Cua does
not relicense it. Installing the extension does not change Cua Driver's MIT license, but
redistributing the extension, or offering it to users over a network (for example, inside a
hosted product), can require you to provide the AGPL corresponding source. If your organization
does not accept AGPL components, skip the extension: Cua Driver keeps working, and
`parse_visual_regions` returns `not_installed`. This is not legal advice. See the [third-party
notices and
precautions](https://github.com/trycua/cua/blob/main/libs/cua-driver/docs/perception-third-party-notices.md#before-you-install-redistribute-or-host-the-extension).




### Install and speed

Capture, parsing, Cua Driver startup, and update checks never install the
extension. You inspect a catalog first, then install, check, update, or remove
the extension with `cua-driver extension` commands. A running Driver picks up
an install or removal without a restart.

Parsing runs on the CPU. Measured per screenshot on the canonical harnesses:
about 2 to 2.5 seconds on macOS, 3.5 to 4 seconds on Linux, and 8 to 9 seconds
on Windows. Prefer accessibility or page targets when they exist, and keep
perception for surfaces that expose nothing addressable.

## How it is validated

A tool returning `ok` is not evidence. Each supported behavior is a cell in one
Rust catalog (action × element/pixel × background/foreground × window/desktop
× surface), run against source-built fixture apps in a real desktop session.
A cell passes only when state the app or desktop owns changed, and, for
background cells, when focus, z-order, the real cursor, and the foreground app
stayed untouched. An exact refusal also passes; a silent success does not.
Runs keep per-cell video and logs tied to the source commit. Current results
are in [Platform support](</docs/cua-driver/concepts/platform-support>).


---

<!-- page 2 -->

**Страница 2. Platform support** — <https://cua.ai/docs/cua-driver/concepts/platform-support>

# Platform support

Proven operating systems, Linux window systems, and browser routes, with known boundaries and remaining work.

> Agent discovery: use [the Cua documentation index](https://cua.ai/docs/llms.txt) to find related pages and their Markdown URLs.





A capability counts as supported only when a Rust harness test observes the
result in application- or desktop-owned state (see
[How Cua Driver works](</docs/cua-driver/concepts/how-cua-driver-works#how-it-is-validated>)).
Unsupported routes return a structured refusal.

| Level | Meaning |
| --- | --- |
| Supported | Proven against app-owned or desktop-owned state. |
| Supported with limits | Common paths proven; some delivery shapes refuse. |
| Experimental | Backend exists; coverage incomplete. Assume nothing unlisted works. |

## Operating systems

| Platform | APIs | State |
| --- | --- | --- |
| Windows | Win32, UI Automation, native input, window messages | Supported. Coverage: Electron, Tauri, WPF, WinUI 3, WebView2. Some background Chromium gestures and elevated-integrity targets refuse or are unproven. |
| macOS | AppKit, Accessibility, Quartz/HID, ScreenCaptureKit | Supported. Coverage: Electron, Tauri, AppKit, SwiftUI, WKWebView. Needs Accessibility and Screen Recording. Some background scroll and drag shapes refuse. |
| Linux X11 | X11/EWMH, XTest, AT-SPI | Supported with toolkit limits. Toolkits that reject synthetic background events get an explicit refusal. |
| Linux Wayland | AT-SPI plus compositor-specific discovery, capture, activation, and portal input | Supported with compositor limits. Semantic background actions work where the app exposes them; raw input to an occluded window generally does not. |

## Linux window systems

"Wayland" is not one API: each compositor exposes different discovery,
capture, activation, and input. Native Wayland is opt-in with
`CUA_DRIVER_RS_ENABLE_WAYLAND=1`; without it, Wayland sessions use XWayland
routes where the app has a real X11 window.

| Environment | State | Proven | Main limits |
| --- | --- | --- | --- |
| X11/Xorg | Supported | Discovery, capture, AT-SPI, foreground input, semantic background actions, desktop scope | Raw background delivery depends on the toolkit. |
| Sway (wlroots) | Supported with limits | The full Electron, Tauri, GTK, and capture catalog | Focus-bound raw background input refuses. Other wlroots compositors unproven. |
| niri | Supported with limits | The full Electron, Tauri, GTK, and capture catalog on floating windows in a nested niri session; tiled windows once niri reports their position | Needs niri 25.08 or later. No background input. Releases after 26.04 expose per-toplevel capture (niri#4599), and window capture uses that exact toplevel source; 26.04 has no per-toplevel protocol, so placed windows are cropped from the output. Tiled windows get window-coordinate input, and cropped window capture, only on niri releases that report `tile_pos_in_workspace_view` for them (niri#4711, after 26.04), and only while they intersect the workspace view; on 26.04 both refuse a tiled window and point at `get_desktop_state`. Window capture copies the window's output, including with several outputs, and `get_desktop_state`/desktop-scope input use the composed bounding box; window-coordinate input still needs one output. Overlapping floating windows refuse pointer input and output crops; the toplevel source captures a covered window's own content. Keep animations under 1 s. Client-side-decorated apps need `prefer-no-csd` for element frames; when frames are omitted, `get_window_state` returns `frame_suppressed` and `frame_suppressed_reason`. |
| GNOME/Mutter | Supported with limits | AT-SPI, GTK controls, compositor geometry and capture, foreground activation, portal/libei input | Needs the bundled [WinRects Shell helper](</docs/cua-driver/quickstart>) and one Shell restart. Portal video recording incomplete. |
| KDE/KWin | Experimental | Plasma 6 startup, GTK AT-SPI discovery, portal availability | Raw target-addressed input runs only in the foreground with the optional Cua KWin helper's input gate loaded, and otherwise refuses. Desktop video through the portal ScreenCast needs a `portal-capture` build and a one-time portal monitor grant. |
| Hyprland / Omarchy | Experimental | [Qualified isolated input](#hyprland-and-omarchy) since 0.24.0 | Does not inherit Sway coverage. |
| `cua-compositor` (nested) | Experimental | Native GTK behavior, capture, per-surface raw input | Owns its own compositor; says nothing about stock Wayland. |
| XWayland | Supported with limits | X11 routes for real X11 windows; AT-SPI fallback | Depends on whether the app actually uses X11. |

X11 window capture supports packed 16-, 24-, and 32-bit TrueColor and
DirectColor images. DirectColor capture reads the window's current colormap for
each frame, including palette changes that do not repaint the window. Other
indexed visual classes remain outside the native capture path.

Distribution names (Ubuntu, Arch) do not matter much; what matters is the
display session and the app's backend. A portal grant belongs to the runtime
that received it and may prompt again after a restart.

### Hyprland and Omarchy

Omarchy is an Arch setup built on Hyprland. Modern Hyprland is not wlroots, so
Sway results do not carry over. An optional Hyprland plugin, off by default and
outside the normal installer, adds two independent agent seats (`Cua-Agent`,
`Cua-Agent-2`) for isolated background input:

- Apps: any native Wayland app that binds the agent seats, such as GTK 3 and 4
  and Qt 6 apps. Before every action the driver checks that the target is a
  native Wayland window of that process, and the plugin refuses an app that never
  bound the agent seat (`client_not_bound`). Chromium and Electron bind only the
  user's seat, so drive their pages with the browser tools.
- Qt 6 apps take background clicks, scrolls and drags but not keys: Qt sends keys
  only to the window the user has active, so background keys refuse
  (`client_drops_background_keys`). To admit a Qt app you have checked
  yourself, list its absolute executable path in
  `$XDG_CONFIG_HOME/cua-driver/hyprland-apps.txt`, one per line. Its results say
  the user admitted it (`admission: "user"`). The list does not admit XWayland,
  Chromium or Electron windows.
- The plugin's Hyprland ABI and compiler toolchain must match the compositor.
- Not covered: XWayland raw input; Unicode and IME; multiple layouts; modified
  pointer gestures.
- Explicit foreground actions change focus and pointer and do not restore them.

Evidence for this feature is recorded in PRs
[#3547](https://github.com/trycua/cua/pull/3547),
[#3557](https://github.com/trycua/cua/pull/3557), and
[#3572](https://github.com/trycua/cua/pull/3572). A menu or list an app opens
in the background, for example from a combo box, opens without taking the
user's keyboard, and a drag-and-drop it starts is cancelled rather than handed
the user's pointer. General Hyprland support
still needs an accepted input and permission design, packaged install and
upgrade proof, and the full native catalog on an integrated candidate.

## Browser routes

Browser mutation always starts from an exact native `(pid, window_id)` binding.

| Surface | Proven | Limit |
| --- | --- | --- |
| Chrome and Edge on Windows | Snapshot, navigate, type, trusted background click, DOM pointer actions, dialogs, file assignment, downloads, frames, multi-tab | Elevated-integrity targets refuse. |
| Chrome on macOS | The same | Trusted pointer input stays in the background, including inactive tabs. |
| Chrome and Edge on Linux X11 | The same, except trusted pointer input | Trusted pointer returns `browser_input_trust_unavailable`; dialogs need foreground. |
| Chrome on Sway | Exact binding when compositor identity and geometry agree | Generic GNOME or KDE Wayland is read-only. |
| Electron (Windows, macOS, X11, Sway) | Typed mutation while one native window maps to one page | A second page or window invalidates the route. |
| Brave, Vivaldi, Opera, Arc | Detected, not release-accepted | Use at your own risk. |
| Tauri, WKWebView, WebKitGTK, split-process WebView2, Safari, Firefox | Browser identity and a clean refusal | Use native accessibility and pixel actions. |

Logged-in profile attachment is covered in [Browsers](</docs/cua-driver/guides/browsers#attach-to-a-logged-in-profile>).

## Boundaries and remaining work

These are operating-system boundaries, not bugs; the driver refuses instead of
working around them:

- **Windows integrity levels:** a lower-integrity process cannot inject input
  into a higher-integrity (elevated) app.
- **Standard Wayland:** an ordinary client cannot send raw input to an
  unfocused, occluded window. AT-SPI actions still work in the background.
- **macOS:** off-Space SwiftUI trees, keyboard commits to minimized windows,
  and apps that accept only HID-tap input. Workarounds are in
  [Troubleshoot](</docs/cua-driver/guides/troubleshoot#known-limits>).

### Off-Space windows on macOS

macOS omits windows on other Spaces from an app's `AXWindows` list. For AppKit
windows, the driver recovers the requested window by its exact CGWindowID, so
`get_window_state`, element actions, and background pixel actions keep working
while the window stays on its Space. The user's current Space, frontmost app,
and keyboard focus do not change. Recovery probes the first 2,000 accessibility
element ids of the app; a window beyond that limit reports
`ax_window_unresolved`. The agent cursor does not paint while an action targets
a window on another Space. Windows virtual desktops and Linux workspaces do not
yet suppress the cursor for off-workspace targets.

### Desktop captures leave out the agent cursor

`get_desktop_state` keeps the driver's own agent cursor and session pill out of
the PNG it returns. Every response reports the outcome in
`structuredContent.agent_overlay_capture`: `excluded` with the native `method`,
`not_present` when no overlay pixels were on screen, or `not_excluded` with a
`reason`.

| Platform | How the cursor is left out |
| --- | --- |
| macOS 14 or later | ScreenCaptureKit display filter; the `screencapture` fallback reports `not_excluded`. |
| Windows 10 2004 or later | `WDA_EXCLUDEFROMCAPTURE` for the length of the capture; older builds report `not_excluded`. |
| Linux X11 | The overlay hides for the root grab (`method` ends in `+x11_save_under` without a compositor). |
| Linux Wayland | The compositor draws the cursor into the output; captures report `not_excluded`. |

Open evidence gaps, with no dates promised: broader WPF and WinUI 3 gestures,
WebView2 native input, a controlled `background_uipi_blocked` fixture, more
AppKit actions and SwiftUI popovers, real-Xorg multi-pointer, GNOME and KDE
renderer catalogs, and the full nested-compositor catalog. A row changes only
when an unchanged catalog cell produces new app-owned evidence at an exact
source commit.



**Note**


Contributors: source layout, harnesses, and runner commands are in the repository's
`libs/cua-driver/README.md` and `libs/cua-driver/docs/test-harnesses-guide.md`.


---

<!-- page 3 -->

**Страница 3. MCP tools — all tools** — <https://cua.ai/docs/cua-driver/reference/mcp-tools>

# All tools

Every tool cua-driver serves over MCP on macOS, Linux and Windows, with its parameters.

> Agent discovery: use [the Cua documentation index](https://cua.ai/docs/llms.txt) to find related pages and their Markdown URLs.





`cua-driver mcp` serves these tools over stdio. Every tool also runs from the shell as `cua-driver <tool> '<json-args>'` (or `cua-driver call <tool>` through the daemon), with the same code path. Where a tool's text or schema differs by platform, its entry has one tab per platform; the choice persists across pages.

On Windows and Linux, bare `cua-driver mcp` owns its runtime and stops it on stdin EOF. On macOS it proxies to the installed `CuaDriver.app` daemon so Accessibility and Screen Recording grants keep the app identity; `--socket` selects an explicit daemon endpoint on every platform. See [the process model](</docs/cua-driver/concepts/how-cua-driver-works#processes-and-sessions>) for the lifecycle.

## Common parameters

These parameters have the same shape on macOS, Windows and Linux (composed from shared schema fragments and held together by a CI consistency gate).

| Parameter | Tools | Meaning |
| --- | --- | --- |
| `session` | every action and cursor tool | Optional public run label. Repeat it on every call of multi-call work; it is not sticky. Without it, the call uses the connection's private implicit session. A label is never caller identity or authorization. |
| `target` | `move_cursor`, `click`, `drag`, `scroll`, `type_text`, `press_key`, `hotkey` | The preferred per-call target: `{kind:"window", pid, window_id}` or `{kind:"desktop", display_id:"primary"}`. Cannot be combined with the legacy `scope`, `pid` or `window_id`. |
| `delivery_mode` | `click`, `double_click`, `right_click`, `drag`, `scroll`, `type_text`, `press_key`, `hotkey` | `"background"` (the default) acts without fronting or raising the target. `"foreground"` briefly fronts it, acts, and restores the previous front window: use it only after a background attempt reports it did not land. Omitted or unknown values fall back to `"background"`. |
| `include_screenshot` | `get_window_state` | Default `true` (tree and screenshot). `false` returns the tree only, for re-indexing before an element action. |
| `capture_mode` | `get_window_state` | Deprecated and ignored; still accepted so older callers do not fail. |
| `modifier`, `button`, `element_token` | pointer and element tools | Held modifier keys, the mouse button, and the element handle from the latest `get_window_state` row. Action tools refuse `element_index` and `snapshot_id`. |

The `required` sets are the same on every platform: `click` requires nothing, `scroll` requires `direction`, and `zoom` requires `window_id` plus `x1`, `y1`, `x2`, `y2`. Legacy flat calls still check `pid`: a window action needs it, a desktop action omits it.

The first stateful call on a connection creates its implicit lifecycle session; later unnamed calls on that connection share it. The session's idle TTL is five minutes. Closing the connection, `end_session` or the idle timeout run the same cleanup. After an idle end, that connection's next session-requiring call starts the session again, with the same `session` label or none (`get_session` only reads state and does not); snapshots and element tokens from before the idle end stay retired. A label ended with `end_session` is refused with `session_ended` until `start_session` starts it again.

Each `get_window_state` read replaces the previous snapshot of that window and lists the replaced ids in `invalidated_snapshot_ids`; a token from a replaced snapshot is refused with `stale_element_token`, which names the current snapshots. Window-relative `x, y` and `zoom` need a screenshot read of that window in the same session first (`screenshot_context_missing` otherwise), so pass one `session` label to the read and the actions of a one-shot `cua-driver call` sequence.

A window action may omit `window_id` only when its `pid` owns exactly one eligible top-level window. With several, the driver sends no input and returns `code: "ambiguous_window_target"`, `effect: "refused"` and the candidates; retry with an exact `window_id` from that result or from `list_windows`. A `pid` with no eligible window returns `window_target_not_found`.

## Action results

`click`, `double_click`, `right_click`, `drag`, `scroll`, `type_text`, `press_key`, `hotkey` and `set_value` return these structured fields:

| Field | Type | Meaning |
| --- | --- | --- |
| `path` | string | The delivery rung that ran: `ax`, `cgevent`, `cgevent_fg`, `key_events`, `key_events_fg`, `pixel`, `x11_atspi`, `x11_pixel`, `x11_pixel_fg` or `msaa`. |
| `verified` | boolean or absent | `true`: the effect was read back through accessibility. `false`: the action ran but is unconfirmed. Absent: the tool does not verify. |
| `effect` | string | `confirmed`, `unverifiable` or `suspected_noop`. |
| `escalation` | object or absent | Present when the driver recommends the next rung: `{recommended: "px" \| "foreground" \| "page", reason}`. |

`get_window_state` may return `degraded: true` with a `degraded_reason` when the accessibility walk found no actionable elements (bridge not up, not on the session bus, or a non-accessible surface). Treat `elements: []` as incomplete then, and act by pixel on the screenshot in the same response.

## App and window tools

List, launch, quit, front and arrange apps and windows. [Reference](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#app-and-window-tools>).

| Tool | Description | Platforms |
| --- | --- | --- |
| [`list_apps`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#list_apps>) | List macOS apps, both currently running and installed-but-not-running, with per-app state flags: - running: is a process for this app live? | macOS, Linux, Windows |
| [`list_windows`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#list_windows>) | List top-level windows known to WindowServer, including off-screen ones (minimized, other Space, hidden): without `pid`, normal windows (layer 0) and modal panels (visible, panel-sized layer-8 windows: alerts, open and save panels, app-modal dialogs); with `pid`, every layer. | macOS, Linux, Windows |
| [`launch_app`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#launch_app>) | Launch a macOS app in the background: the target does NOT come to the foreground. | macOS, Linux, Windows |
| [`kill_app`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#kill_app>) | Force-terminate a process by pid (kill -9 equivalent on macOS / Linux; taskkill /F equivalent on Windows). | macOS, Linux, Windows |
| [`bring_to_front`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#bring_to_front>) | Persistently activate an app and leave it in the foreground. | macOS, Linux, Windows |
| [`set_window_frame`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#set_window_frame>) | Set one exact top-level window's frame in the desktop-coordinate space reported by list_windows and verify the resulting geometry through an independent readback. | macOS, Linux, Windows |
| [`invoke_menu`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#invoke_menu>) | Resolve an exact application-menu path one live native level at a time and normally invoke its final item through accessibility APIs. | macOS, Linux, Windows |
| [`debug_window_info`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#debug_window_info>) | Diagnostic: dump everything cua-driver sees about a pid's top-level windows from the daemon's session perspective. | Windows |

## Window state tools

Screenshots, accessibility trees, verification and visual regions of a window. [Reference](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#window-state-tools>).

| Tool | Description | Platforms |
| --- | --- | --- |
| [`get_window_state`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#get_window_state>) | Snapshot a window: the accessibility tree plus a screenshot. | macOS, Linux, Windows |
| [`get_accessibility_tree`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#get_accessibility_tree>) | DEPRECATED, removed in the first release after 26 Nov 2026. | macOS, Linux, Windows |
| [`verify_state`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#verify_state>) | Deterministically verify bounded predicates against one exact window. | macOS, Linux, Windows |
| [`parse_visual_regions`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#parse_visual_regions>) | Parse one immutable registered capture into model-neutral text and icon regions. | macOS, Linux, Windows |

## Screen tools

The desktop, screen size, cursor position, zoomed crops and agent displays. [Reference](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#screen-tools>).

| Tool | Description | Platforms |
| --- | --- | --- |
| [`get_desktop_state`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#get_desktop_state>) | Capture the full display. | macOS, Linux, Windows |
| [`get_screen_size`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#get_screen_size>) | Return the logical size of the main display in points plus its backing scale factor. | macOS, Linux, Windows |
| [`get_cursor_position`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#get_cursor_position>) | Return the current mouse cursor position in screen points (origin top-left). | macOS, Linux, Windows |
| [`zoom`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#zoom>) | Capture a cropped JPEG of a window region (x1,y1)–(x2,y2) in screenshot pixel coordinates, with 20% padding added on each side. | macOS, Linux, Windows |
| [`agent_display`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#agent_display>) | Create, list or remove a virtual display the agent works on, so app windows can be moved off the user's screen with set_window_frame (use the returned x, y, width, height as the target area; screenshots of a virtual display are 1:1, not Retina). | macOS |

## Click tool

Click by element or pixel. [Reference](</docs/cua-driver/reference/mcp-tools/click-and-type#click-tool>).

| Tool | Description | Platforms |
| --- | --- | --- |
| [`click`](</docs/cua-driver/reference/mcp-tools/click-and-type#click>) | Click a target pid. | macOS, Linux, Windows |

## Double-click and right-click tools

Double-click and right-click by element or pixel. [Reference](</docs/cua-driver/reference/mcp-tools/click-and-type#double-click-and-right-click-tools>).

| Tool | Description | Platforms |
| --- | --- | --- |
| [`double_click`](</docs/cua-driver/reference/mcp-tools/click-and-type#double_click>) | Double-click at (x, y) or on an AX element identified by element_token. | macOS, Linux, Windows |
| [`right_click`](</docs/cua-driver/reference/mcp-tools/click-and-type#right_click>) | Right-click against a target pid. | macOS, Linux, Windows |

## Pointer tools

Drag, scroll, move the pointer, and press or release buttons. [Reference](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#pointer-tools>).

| Tool | Description | Platforms |
| --- | --- | --- |
| [`drag`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#drag>) | Press-drag-release gesture from (from_x, from_y) to (to_x, to_y) in window-local screenshot pixels: the same space get_window_state returns. | macOS, Linux, Windows |
| [`scroll`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#scroll>) | Scroll the target pid. | macOS, Linux, Windows |
| [`move_cursor`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#move_cursor>) | Move a cursor to (x, y). | macOS, Linux, Windows |
| [`mouse_button_down`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#mouse_button_down>) | Press and hold a mouse button at (x,y) via background X11 delivery. | Linux |
| [`mouse_button_up`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#mouse_button_up>) | Release a previously-held mouse button via background X11 delivery. | Linux |
| [`mouse_drag`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#mouse_drag>) | Move a previously-held mouse button to a new point via background X11 delivery. | Linux |
| [`parallel_mouse_drag`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#parallel_mouse_drag>) | Run multiple mouse drag gestures concurrently via Linux MPX/XI2 virtual master pointers. | Linux |

## Typing tools

Type text into a field or window. [Reference](</docs/cua-driver/reference/mcp-tools/click-and-type#typing-tools>).

| Tool | Description | Platforms |
| --- | --- | --- |
| [`type_text`](</docs/cua-driver/reference/mcp-tools/click-and-type#type_text>) | Insert text via `AXSetAttribute(kAXSelectedText)` into the element given by `element_token`, or the pid's focused element. | macOS, Linux, Windows |

## Key and shortcut tools

Press keys and keyboard shortcuts. [Reference](</docs/cua-driver/reference/mcp-tools/click-and-type#key-and-shortcut-tools>).

| Tool | Description | Platforms |
| --- | --- | --- |
| [`press_key`](</docs/cua-driver/reference/mcp-tools/click-and-type#press_key>) | Press and release one key. | macOS, Linux, Windows |
| [`hotkey`](</docs/cua-driver/reference/mcp-tools/click-and-type#hotkey>) | Press a key combination: e.g. | macOS, Linux, Windows |

## Value and clipboard tools

Set element values and read or write the clipboard. [Reference](</docs/cua-driver/reference/mcp-tools/click-and-type#value-and-clipboard-tools>).

| Tool | Description | Platforms |
| --- | --- | --- |
| [`set_value`](</docs/cua-driver/reference/mcp-tools/click-and-type#set_value>) | Set an element's value by `element_token`. | macOS, Linux, Windows |
| [`clipboard_read`](</docs/cua-driver/reference/mcp-tools/click-and-type#clipboard_read>) | List available system clipboard types and optionally return privacy-sensitive plain text. | macOS, Linux, Windows |
| [`clipboard_write`](</docs/cua-driver/reference/mcp-tools/click-and-type#clipboard_write>) | Replace the system clipboard with exactly one value: plain text, an image from an absolute local path, or a file URL from an absolute local path. | macOS, Linux, Windows |

## Batch and script tools

Run several action tools, or a script that drives them, in one call. [Reference](</docs/cua-driver/reference/mcp-tools/batch-recording-and-settings#batch-and-script-tools>).

| Tool | Description | Platforms |
| --- | --- | --- |
| [`run_steps`](</docs/cua-driver/reference/mcp-tools/batch-recording-and-settings#run_steps>) | The default way to act: run one or more action tools in ONE call, in order, stop at the first failure, and (with `observe`) get what changed in the same response. | macOS, Linux, Windows |
| [`run_script`](</docs/cua-driver/reference/mcp-tools/batch-recording-and-settings#run_script>) | Run a JavaScript program that drives apps through Cua Driver, in ONE call: loops, conditions, reads and checks between actions, and only the result comes back. | macOS, Linux, Windows |

## Page tools

Read and act on web pages, and prepare and navigate browsers. [Reference](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#page-tools>).

| Tool | Description | Platforms |
| --- | --- | --- |
| [`page`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#page>) | Read-only legacy browser compatibility tool: read a page's text or query its DOM. | macOS, Linux, Windows |
| [`get_browser_state`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#get_browser_state>) | Read-only browser inspection. | macOS, Linux, Windows |
| [`browser_prepare`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#browser_prepare>) | Attach the browser tools to a browser. | macOS, Linux, Windows |
| [`browser_navigate`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#browser_navigate>) | Navigate one tab of an exactly-bound browser target to a new URL (http/https/about only). | macOS, Linux, Windows |
| [`browser_motion_policy`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#browser_motion_policy>) | Apply or clear the standard prefers-reduced-motion media emulation for one exactly-bound driver-owned browser tab. | macOS, Linux, Windows |

## Browser input tools

Exact browser input over CDP: clicks, typing, pointer, dialogs, files and downloads. [Reference](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#browser-input-tools>).

| Tool | Description | Platforms |
| --- | --- | --- |
| [`browser_click`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#browser_click>) | Click a page element (by ref) or viewport coordinates in an exactly-bound tab. | macOS, Linux, Windows |
| [`browser_type`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#browser_type>) | Type text into an exactly-bound tab via the Input domain. | macOS, Linux, Windows |
| [`browser_select`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#browser_select>) | Select one option of a native HTML &lt;select&gt; ref on an exactly-bound tab without opening its popup. | macOS, Linux, Windows |
| [`browser_pointer`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#browser_pointer>) | Perform hover, right-click, double-click, scroll, or drag in an exactly-bound browser tab. | macOS, Linux, Windows |
| [`browser_dialog`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#browser_dialog>) | Inspect or resolve a page-owned JavaScript alert, confirm, prompt, or beforeunload dialog on one exactly-bound tab. | macOS, Linux, Windows |
| [`browser_set_input_files`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#browser_set_input_files>) | Assign one or more explicit absolute local files to an exact live &lt;input type=file&gt; ref through CDP. | macOS, Linux, Windows |
| [`browser_download`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#browser_download>) | Trigger one download through an exact live browser ref and save it inside an explicitly approved directory. | macOS, Linux, Windows |

## Session tools

Start, inspect and end lifecycle sessions. [Reference](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#session-tools>).

| Tool | Description | Platforms |
| --- | --- | --- |
| [`start_session`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#start_session>) | Optionally create or return a lifecycle session before acting. | macOS, Linux, Windows |
| [`get_session`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#get_session>) | Read content-free lifecycle, cursor, recording, and idle status for one session visible to this authenticated transport. | macOS, Linux, Windows |
| [`list_sessions`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#list_sessions>) | List content-free lifecycle summaries attached to this authenticated transport lease. | macOS, Linux, Windows |
| [`end_session`](</docs/cua-driver/reference/mcp-tools/apps-windows-and-screen#end_session>) | End one visible lifecycle session and run its cursor, recording, configuration, and other cleanup hooks exactly once. | macOS, Linux, Windows |

## Agent cursor tools

Show, animate and style the agent cursor. [Reference](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#agent-cursor-tools>).

| Tool | Description | Platforms |
| --- | --- | --- |
| [`set_agent_cursor_enabled`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#set_agent_cursor_enabled>) | Show or hide the agent cursor owned by a session. | macOS, Linux, Windows |
| [`set_agent_cursor_motion`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#set_agent_cursor_motion>) | Configure the movement style, timing, effects and visibility timing for a session cursor. | macOS, Linux, Windows |
| [`set_agent_cursor_theme`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#set_agent_cursor_theme>) | Select an already-installed cursor theme for a session. | macOS, Linux, Windows |
| [`set_agent_cursor_badge`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#set_agent_cursor_badge>) | Show or hide the session label text beneath a session's cursor. | macOS, Linux, Windows |
| [`get_agent_cursor_state`](</docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser#get_agent_cursor_state>) | Return the session cursor's theme, semantic playback, position, visibility, motion, and badge settings. | macOS, Linux, Windows |

## Recording tools

Record and replay trajectories. [Reference](</docs/cua-driver/reference/mcp-tools/batch-recording-and-settings#recording-tools>).

| Tool | Description | Platforms |
| --- | --- | --- |
| [`start_recording`](</docs/cua-driver/reference/mcp-tools/batch-recording-and-settings#start_recording>) | Start trajectory recording for the calling session. | macOS, Linux, Windows |
| [`stop_recording`](</docs/cua-driver/reference/mcp-tools/batch-recording-and-settings#stop_recording>) | Stop trajectory recording. | macOS, Linux, Windows |
| [`get_recording_state`](</docs/cua-driver/reference/mcp-tools/batch-recording-and-settings#get_recording_state>) | Report the current trajectory recorder state: whether recording is enabled, the output directory (when enabled), and the 1-based counter for the next turn folder that will be written. | macOS, Linux, Windows |
| [`replay_trajectory`](</docs/cua-driver/reference/mcp-tools/batch-recording-and-settings#replay_trajectory>) | DEPRECATED, removed in the first release after 26 Nov 2026. | macOS, Linux, Windows |
| [`install_ffmpeg`](</docs/cua-driver/reference/mcp-tools/batch-recording-and-settings#install_ffmpeg>) | DEPRECATED, removed in the first release after 26 Nov 2026. | macOS, Linux, Windows |

## Configuration and maintenance tools

Configuration, permissions, health, updates, extensions and on-demand guides. [Reference](</docs/cua-driver/reference/mcp-tools/batch-recording-and-settings#configuration-and-maintenance-tools>).

| Tool | Description | Platforms |
| --- | --- | --- |
| [`get_config`](</docs/cua-driver/reference/mcp-tools/batch-recording-and-settings#get_config>) | Return the current cua-driver-rs configuration. | macOS, Linux, Windows |
| [`set_config`](</docs/cua-driver/reference/mcp-tools/batch-recording-and-settings#set_config>) | Update cua-driver-rs configuration. | macOS, Linux, Windows |
| [`check_permissions`](</docs/cua-driver/reference/mcp-tools/batch-recording-and-settings#check_permissions>) | Report TCC permission status for Accessibility and Screen Recording. | macOS, Linux, Windows |
| [`health_report`](</docs/cua-driver/reference/mcp-tools/batch-recording-and-settings#health_report>) | Single-call end-to-end driver diagnostics. | macOS, Linux, Windows |
| [`check_for_update`](</docs/cua-driver/reference/mcp-tools/batch-recording-and-settings#check_for_update>) | Check the saved stable/nightly Cua Driver channel for a release on GitHub. | macOS, Linux, Windows |
| [`install_extension`](</docs/cua-driver/reference/mcp-tools/batch-recording-and-settings#install_extension>) | Preview or install one Driver-managed optional extension. | macOS, Linux, Windows |
| [`get_guide`](</docs/cua-driver/reference/mcp-tools/batch-recording-and-settings#get_guide>) | Read Cua Driver guidance on demand, taken from the guide bundled with this driver (no skill install needed). | macOS, Linux, Windows |


---

<!-- page 4 -->

**Страница 4. MCP tools — apps, windows and screen** — <https://cua.ai/docs/cua-driver/reference/mcp-tools/apps-windows-and-screen>

# Apps, windows and screen

Apps and windows, window state and screenshots, the screen, and lifecycle sessions.

> Agent discovery: use [the Cua documentation index](https://cua.ai/docs/llms.txt) to find related pages and their Markdown URLs.







| Tool | Description | Platforms |
| --- | --- | --- |
| [`list_apps`](#list_apps) | List macOS apps, both currently running and installed-but-not-running, with per-app state flags: - running: is a process for this app live? | macOS, Linux, Windows |
| [`list_windows`](#list_windows) | List top-level windows known to WindowServer, including off-screen ones (minimized, other Space, hidden): without `pid`, normal windows (layer 0) and modal panels (visible, panel-sized layer-8 windows: alerts, open and save panels, app-modal dialogs); with `pid`, every layer. | macOS, Linux, Windows |
| [`launch_app`](#launch_app) | Launch a macOS app in the background: the target does NOT come to the foreground. | macOS, Linux, Windows |
| [`kill_app`](#kill_app) | Force-terminate a process by pid (kill -9 equivalent on macOS / Linux; taskkill /F equivalent on Windows). | macOS, Linux, Windows |
| [`bring_to_front`](#bring_to_front) | Persistently activate an app and leave it in the foreground. | macOS, Linux, Windows |
| [`set_window_frame`](#set_window_frame) | Set one exact top-level window's frame in the desktop-coordinate space reported by list_windows and verify the resulting geometry through an independent readback. | macOS, Linux, Windows |
| [`invoke_menu`](#invoke_menu) | Resolve an exact application-menu path one live native level at a time and normally invoke its final item through accessibility APIs. | macOS, Linux, Windows |
| [`debug_window_info`](#debug_window_info) | Diagnostic: dump everything cua-driver sees about a pid's top-level windows from the daemon's session perspective. | Windows |
| [`get_window_state`](#get_window_state) | Snapshot a window: the accessibility tree plus a screenshot. | macOS, Linux, Windows |
| [`get_accessibility_tree`](#get_accessibility_tree) | DEPRECATED, removed in the first release after 26 Nov 2026. | macOS, Linux, Windows |
| [`verify_state`](#verify_state) | Deterministically verify bounded predicates against one exact window. | macOS, Linux, Windows |
| [`parse_visual_regions`](#parse_visual_regions) | Parse one immutable registered capture into model-neutral text and icon regions. | macOS, Linux, Windows |
| [`get_desktop_state`](#get_desktop_state) | Capture the full display. | macOS, Linux, Windows |
| [`get_screen_size`](#get_screen_size) | Return the logical size of the main display in points plus its backing scale factor. | macOS, Linux, Windows |
| [`get_cursor_position`](#get_cursor_position) | Return the current mouse cursor position in screen points (origin top-left). | macOS, Linux, Windows |
| [`zoom`](#zoom) | Capture a cropped JPEG of a window region (x1,y1)–(x2,y2) in screenshot pixel coordinates, with 20% padding added on each side. | macOS, Linux, Windows |
| [`agent_display`](#agent_display) | Create, list or remove a virtual display the agent works on, so app windows can be moved off the user's screen with set_window_frame (use the returned x, y, width, height as the target area; screenshots of a virtual display are 1:1, not Retina). | macOS |
| [`start_session`](#start_session) | Optionally create or return a lifecycle session before acting. | macOS, Linux, Windows |
| [`get_session`](#get_session) | Read content-free lifecycle, cursor, recording, and idle status for one session visible to this authenticated transport. | macOS, Linux, Windows |
| [`list_sessions`](#list_sessions) | List content-free lifecycle summaries attached to this authenticated transport lease. | macOS, Linux, Windows |
| [`end_session`](#end_session) | End one visible lifecycle session and run its cursor, recording, configuration, and other cleanup hooks exactly once. | macOS, Linux, Windows |

Served by `cua-driver mcp`; see [MCP tools](</docs/cua-driver/reference/mcp-tools>) for every tool.

## App and window tools

List, launch, quit, front and arrange apps and windows.

### `list_apps`

Effect: read-only, idempotent. Platforms: macOS, Linux, Windows.




**macOS**



List macOS apps, both currently running and installed-but-not-running, with per-app state flags:

- running: is a process for this app live? (pid is 0 when false)
- active: is it the system-frontmost app? (implies running)
- launch_path: filesystem path to the `.app` bundle, when known. Pass this as `name` to `launch_app` to start the app cold.
- kind: `"desktop"` for `.app` bundles on macOS.
- last_used: RFC3339 timestamp from the bundle's filesystem mtime, when readable.

Optional fields (bundle_id, launch_path, kind, last_used) are omitted when unknown, never null.

Standalone running entries include only apps with NSApplicationActivationPolicyRegular: background helpers and system UI agents are filtered out. Installed apps resolve their running/pid state against all live processes by bundle identifier, so an installed app whose process runs as an accessory (LSUIElement / menu-bar apps, e.g. Cua Driver itself) still reports its live pid. Installed apps come from scanning /Applications, /Applications/Utilities, ~/Applications, /System/Applications, and /System/Applications/Utilities.

Use this for "is X installed?" as well as "is X running?"; the list includes every installed app. To get an open app's pid and window_id, call list_windows(&#123;app: "Name"&#125;) instead, which also gives per-window state (on-screen, on-current-Space, minimized, window titles). For just opening an app, running or not, call launch_app(&#123;bundle_id: ...&#125;) directly; list_apps is not a prerequisite.






**Linux**



List Linux apps, both currently running and installed-but-not-running, with per-app state flags:

- running: is a process for this app live? (pid is 0 when false)
- active: reserved (Linux X11/Wayland focus model differs from frontmost-app); always false.
- kind: `"desktop"` for XDG `.desktop` launcher entries.
- launch_path: the launcher command from `Exec=` (field codes stripped). Pass to `launch_app(launch_path=...)`.
- bundle_id: the XDG "desktop file id"; the `.desktop` file's path relative to its XDG `applications/` root with the `.desktop` suffix stripped and path separators replaced with `-` (e.g. `kde4/konqbrowser.desktop` → `kde4-konqbrowser`).
- last_used: RFC3339 mtime of the `.desktop` file, when readable.
- windows: the app's current top-level windows (same records as list_windows); empty for a process without one.

Running apps come from `/proc`. Installed apps come from XDG Desktop Entry files in $XDG_DATA_HOME/applications and each $XDG_DATA_DIRS entry's applications/ subdir. Entries with `NoDisplay=true` or `Hidden=true` are filtered. A `.desktop` file whose launcher matches a running process (by basename), or whose WM_CLASS a top-level window carries, is merged into a single entry with `running: true`.

Use this for "is X installed?" as well as "is X running?". For per-window state, visibility, geometry, titles, call list_windows instead.






**Windows**



List Windows apps, both currently running and installed-but-not-running, with per-app state flags:

- running: is a process for this app live? (pid is 0 when false)
- active: is it the system-frontmost app? (implies running)
- kind: `"desktop"` for `.exe`-backed apps (resolved from Start-Menu shortcuts) or `"uwp"` for packaged store apps.
- launch_path: what `launch_app` would consume.
* desktop: full `.exe` commandline (path + any arguments preserved from the source `.lnk`; the exe is quoted when it contains whitespace).
* uwp: `shell:appsFolder\{PackageFamilyName}!{AppId}` where `{AppId}` falls back to `App` when the package manifest does not expose a specific Application.Id.
- last_used: RFC3339 mtime of the launcher (`.lnk` for desktop, package install location for UWP), when readable.

Running apps are derived from visible top-level windows + the foreground pid (mirrors NSApplicationActivationPolicyRegular's intent: background services and console processes are excluded). Installed apps are merged from Start-Menu `.lnk` enumeration and the WinRT PackageManager: running processes whose executable matches a Start-Menu target, and running packaged apps whose package identity matches a `uwp` entry, are folded into a single entry with `running: true`.

Use this for "is X installed?" as well as "is X running?". For per-window state, on-screen, minimized, window titles, call list_windows instead. For just opening an app, running or not, call launch_app(&#123;path: ...&#125;) directly; list_apps is not a prerequisite.






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |

### `list_windows`

Effect: read-only, idempotent. Platforms: macOS, Linux, Windows.




**macOS**



List top-level windows known to WindowServer, including off-screen ones (minimized, other Space, hidden): without `pid`, normal windows (layer 0) and modal panels (visible, panel-sized layer-8 windows: alerts, open and save panels, app-modal dialogs); with `pid`, every layer. Use it to find a `pid` and `window_id` for get_window_state; filter with `app` or `pid`, because an unfiltered call lists every window on the host. AppKit-internal helper windows and the driver's own overlay are omitted. The window-sharing indicator macOS attaches to an app while something captures it is listed with kind "window_sharing_indicator"; it is not one of the app's windows, so skip it when picking one.

Per record: window_id, pid, app_name, title, bounds, layer, z_index, is_on_screen, space_ids, current_space_id, on_current_space, and kind on a window-sharing indicator. For the frontmost window take the maximum integer z_index; null means stacking is unavailable, so do not infer it from array order.

**macOS parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `on_screen_only` | `boolean` |  | Drop windows not on the current Space. |
| `pid` | `integer` |  | Only this pid's windows, on every layer. |






**Linux**



List top-level windows. Each record includes z_index (integer or null; higher values are closer to the front; null means stacking order is unavailable and callers must not infer one). To select a frontmost candidate, take the maximum integer z_index; if every value is null, use an explicit fallback instead of relying on array order. Filter with `app` or `pid`: an unfiltered call lists every window on the host.

**Linux parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `on_screen_only` | `boolean` |  | When true, filter to visible windows only. Default false. |
| `pid` | `integer` |  | Only list windows owned by this process ID. |






**Windows**



List every top-level window currently known to the window manager. Each record self-contains its owning app identity so the caller never has to join back against list_apps.

Use this, not list_apps, for any window-level reasoning: "does this app have a visible window right now?", "which of this pid's windows is the main one?".

Per-record fields: window_id (HWND), pid + app_name, title, bounds &#123;x, y, width, height&#125;, layer (always 0), z_index (integer or null; higher values are closer to the front; null means stacking order is unavailable and callers must not infer one), is_on_screen, minimized. To select a frontmost candidate, take the maximum integer z_index; if every value is null, use an explicit fallback instead of relying on array order. The macOS-specific on_current_space / space_ids fields are omitted on Windows; current_space_id is null.

Inputs: pid (optional pid filter), app (app-name filter), on_screen_only (bool, default false). Filter with app or pid: an unfiltered call lists every window. The driver's own overlay is omitted.

**Windows parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `on_screen_only` | `boolean` |  | When true, drop windows that aren't currently on-screen. Default false. |
| `pid` | `integer` |  | Optional pid filter. When set, only this pid's windows are returned. |






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `app` | `string` |  | Only windows of apps with a name that contains this text (case-insensitive), or whose bundle id equals it. On macOS an app answers to its shown, possibly localized name and to its bundle's own name, so `Calculator` matches on every system language. Prefer this or `pid` over an unfiltered call, which returns every window on the host. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |

### `launch_app`

Effect: mutating, idempotent. Platforms: macOS, Linux, Windows.




**macOS**



Launch a macOS app in the background: the target does NOT come to the foreground.

Provide either `bundle_id` (preferred: unambiguous, e.g. `com.apple.calculator`) or `name` (e.g. "Calculator", or the absolute `.app` path from `list_apps` `launch_path`). If both are given, bundle_id wins.

Optional `urls` are handed to the app as open targets: for Finder, pass a folder path to open a backgrounded Finder window there.

Browser DevTools setup belongs to `browser_prepare`, which can prove that a separate isolated profile is driver-owned before enabling CDP.

Optional `webkit_inspector_port`: opens a WebKit inspector server on the specified port (sets WEBKIT_INSPECTOR_SERVER=127.0.0.1:N + TAURI_WEBVIEW_AUTOMATION=1). Use this for Tauri/WebKit-based apps.

Optional `creates_new_application_instance`: when true, forces a new app instance even if one is already running (passes -n to open). Reach for this when another agent or session may drive the SAME app concurrently: it returns a fresh pid + window so each session acts on its own isolated window instead of clobbering one shared instance. Without it, single-instance apps (Calculator, many utilities) hand every caller the same window, so two sessions fight over it.

Optional `additional_arguments`: extra argv strings appended after --args.

Returns the launched app's pid, bundle_id, name, and a `windows` array (same shape as `list_windows`) so callers can skip an extra round-trip before `get_window_state(pid, window_id)`. `launch_state` distinguishes whether the request was sent, the process is running, and a window is ready. When the focus-steal belt-and-braces demotion check ran (target pid ≠ prior frontmost), the response also includes `self_activation_suppressed: bool`; true if focus stayed with the prior frontmost, false if the launched app held focus despite the re-demote attempt.

**macOS parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `additional_arguments` | `string[]` |  | Extra arguments appended after --args when launching. |
| `bundle_id` | `string` |  | App bundle identifier, e.g. com.apple.calculator. Preferred over name. |
| `creates_new_application_instance` | `boolean` |  | When true, force a new app instance even if already running (open -n). Use for concurrent multi-agent/multi-session work so each session gets an isolated instance + window instead of sharing one: on single-instance apps (e.g. Calculator) every caller otherwise gets the same window and the sessions clobber each other. |
| `name` | `string` |  | App display name, or absolute path to a .app bundle (e.g. launch_path from list_apps). Used only when bundle_id is absent. |
| `urls` | `string[]` |  | Optional file paths or URLs to open with the app (e.g. a folder path for Finder). |
| `webkit_inspector_port` | `integer` |  | Open a WebKit inspector server on this port (sets WEBKIT_INSPECTOR_SERVER env var). |






**Linux**



Launch a Linux app in the background. Provide launch_path (preferred: round-trip the value from list_apps), name (tried as a direct command, then matched against installed .desktop applications, then handed to xdg-open if it is a URL or existing file path), bundle_id (ignored on Linux), or urls (list of URLs to open). Resolution precedence: launch_path &gt; name &gt; bundle_id. Errors when the name resolves to nothing launchable.

**Linux parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `additional_arguments` | `string[]` |  | Extra command-line arguments passed to the launched process. |
| `bundle_id` | `string` |  | Ignored on Linux (macOS/Windows concept). |
| `launch_path` | `string` |  | Round-trip the `launch_path` returned by `list_apps`: the Exec= command from the .desktop file with XDG field codes already stripped. Highest precedence on Linux; spawned directly via the system shell. |
| `name` | `string` |  | App name or command to launch. Tried as a direct command first, then matched against installed .desktop applications (exact display name, desktop-file id, or Exec basename; else an unambiguous display-name substring). |
| `urls` | `string[]` |  | URLs to open via xdg-open. |






**Windows**



Launch a Windows app hidden: the driver never brings the target to the foreground, the target's window is launched with SW_SHOWNOACTIVATE so it does not steal focus from whatever is currently frontmost.

Provide either `bundle_id` / `name` / `aumid` (resolved as below) or `path` (full path to an executable). If both `name` and `path` are given, `path` wins. `urls` opens each URL in the default browser without activating it.

Routing order: explicit `aumid` (or a `bundle_id` containing `!`) activates the packaged app via `IApplicationActivationManager::ActivateApplication`, returning the real packaged-process pid; required on Win11 for built-in apps like Notepad, Calculator, and Paint, which now ship as Microsoft Store packages where the legacy .exe in System32 is a ~7 KB stub that exits immediately. A plain `name` first attempts a `shell:AppsFolder` lookup; packaged matches use the activation manager while desktop registrations are launched through their shell parsing path. A miss falls back to ShellExecuteEx's PATH search.

Returns the launched app's pid, name, active flag, AND a `windows` array: same per-window shape `list_windows` returns. When the launch settles but no window has materialized yet (transient; rare), `windows` comes back empty: call `list_windows(pid)` explicitly a moment later. `bundle_id` in the response is set to the AUMID actually used for packaged-app launches and `null` for ShellExecuteEx launches.

Windows-only field: `path` (Swift uses `bundle_id` since macOS apps resolve via LaunchServices; Windows has no LaunchServices, so `path` is the canonical form). The macOS-specific `webkit_inspector_port`, `creates_new_application_instance`, and `additional_arguments` fields are accepted; `additional_arguments` is honored (forwarded as ShellExecuteEx parameters or as the AUMID activation arguments string). The remaining macOS-only fields currently no-op on Windows.

**Windows parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `additional_arguments` | `string[]` |  | Extra command-line arguments passed to the launched process (or activation arguments for packaged apps). |
| `aumid` | `string` |  | Explicit AUMID for a packaged app. Cleaner alternative to overloading `bundle_id`. Takes precedence over `bundle_id` / `name` when present. |
| `bundle_id` | `string` |  | App User Model ID (AUMID) for a packaged app: pattern `{PackageFamilyName}!{ApplicationId}`, e.g. `Microsoft.WindowsNotepad_8wekyb3d8bbwe!App`. Falls back to a `name` alias if no `!` is present. Either bundle_id, name, aumid, path, or launch_path must be provided. |
| `creates_new_application_instance` | `boolean` |  | Accepted for parity; no-op on Windows (ShellExecuteEx always creates a new process). |
| `launch_path` | `string` |  | Round-trip the `launch_path` returned by `list_apps`. Highest precedence: when set, this exact string is handed to ShellExecuteEx unchanged. For Windows desktop apps it's the full `.exe` commandline (path + arguments preserved from the source shortcut); for UWP apps it's `shell:appsFolder\{PackageFamilyName}!{AppId}`. For precise UWP pid capture, prefer `aumid` over `launch_path`. |
| `name` | `string` |  | App display name. Tried against the `shell:AppsFolder` index first for packaged-app lookup; on a miss, passed to ShellExecuteEx's PATH search. |
| `path` | `string` |  | Full path to executable. Windows-only; takes precedence over name/bundle_id/aumid (but not over `launch_path`). |
| `start_minimized` | `boolean` |  | When true, launch the app's window minimized to the taskbar instead of restored-but-not-activated. Use this when the agent wants to drive the app entirely in the background: the user's previously-frontmost window (e.g. terminal) stays visually on top. Desktop launches hold the foreground lock through startup and use SW_SHOWMINNOACTIVE; packaged-app activation remains broker-controlled and receives a best-effort SW_SHOWMINNOACTIVE post-pass. UIA / background dispatch still work on a minimized window; only window screenshots and `delivery_mode:"foreground"` need it restored. |
| `urls` | `string[]` |  | URLs to open in the default browser via ShellExecuteEx (no activation). |
| `webkit_inspector_port` | `integer` |  | Accepted for cross-platform parity; no-op on Windows. |






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |

### `kill_app`

Effect: destructive, idempotent. Platforms: macOS, Linux, Windows.




**macOS**



Force-terminate a process by pid (kill -9 equivalent on macOS / Linux; taskkill /F equivalent on Windows). Use as escalation when the cooperative close path (hotkey cmd+q on macOS, click-the-X on Windows) failed to make the process exit. Unsaved state is lost: prefer the cooperative path first.






**Linux**



Force-terminate a process by pid (kill -9 equivalent on Linux). Use as escalation when the cooperative close path failed to make the process exit. Unsaved state is lost: prefer the cooperative path first.






**Windows**



Force-terminate a process by pid. Use when the standard close path (Alt+F4 / WM_CLOSE via `click` on the X button) fails to make the process exit: typical for UWP / WinUI3 apps (Calculator, Photos, modern Notepad) that route WM_CLOSE into a suspended-but-resident state. Equivalent to `taskkill /F /PID <pid>`. Unsaved state is lost. Prefer the click-the-X path first; only escalate to `kill_app` when polite close didn't terminate.






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `pid` | `integer` | required | PID of the process to terminate. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |

**Example arguments**

```json
{"pid":1}
```

### `bring_to_front`

Effect: mutating, idempotent. Platforms: macOS, Linux, Windows.




**macOS**



Persistently activate an app and leave it in the foreground. Most input does not need this; use it only for a focus-proxy surface that must remain foreground across interactions. With window_id, success means the exact ordinary macOS window was independently verified as the frontmost process's focused window and the front window of that process on the display it sits on. `exact_window_effect.frontmost_ordinary` additionally reports whether it is first in the global WindowServer layer-0 order; another application (an always-raised utility window, another display's front window) can hold that spot without the requested window losing keyboard focus, so it is reported and not required. `exact_window_effect.unobstructed` is false when another ordinary (layer-0) window lies over part of the target, and `observed.occluding_window` names the frontmost one. It may intercept desktop pointer input at a covered point, even after a verified activation. Request acceptance alone is reported as a partial result, never as activation. This DOES steal foreground and does NOT restore the previously frontmost application.

**macOS parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `pid` | `integer` | required | Process ID of the app to activate. |
| `window_id` | `integer` |  | CGWindowID to verify as the focused, frontmost window. Omit to activate the app only. |






**Linux**



Persistently activate a window so subsequent input lands on it. This deliberately breaks the no-foreground contract and is not part of the normal input ladder. For an ordinary `background_unavailable` response, retry only the refused action with `delivery_mode:"foreground"`; the input tool performs its own activate, act, and restore sequence. Use `bring_to_front` only for a focus-proxy surface that must remain foreground across multiple calls, such as a remote desktop session, or when repeated action-scoped activation prevents the remote surface from accepting input. X11: EWMH _NET_ACTIVE_WINDOW activation (the `wmctrl -a` equivalent, with proper timestamp handling to beat focus-stealing prevention). Wayland: activates through a target-addressable compositor adapter (wlroots foreign-toplevel or the GNOME Shell helper) and refuses when the compositor offers no safe adapter. Matches the macOS / Windows bring_to_front rung.

**Linux parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `pid` | `integer` | required | Process ID of the app to activate. |
| `window_id` | `integer` |  | X11 window id (xid) to activate. If omitted, the first window of `pid` is used. |






**Windows**



Activate `pid`'s window (or `window_id` if specified) -- bring it to the OS foreground.

**This deliberately breaks the no-foreground contract.** It is not part of the normal input ladder. For an ordinary `background_unavailable` response, retry only the refused action with `delivery_mode:"foreground"`; the input tool performs its own activate, act, and restore sequence. Use `bring_to_front` only for a focus-proxy surface that must remain foreground across multiple calls, such as an RDP or Windows App session, or when repeated action-scoped activation prevents the remote surface from accepting input.

Implementation uses the `AttachThreadInput` trick to bypass Windows' foreground-lock when the daemon is not at UIAccess integrity. Returns structured `{previous_fg_hwnd, now_fg_hwnd}` so callers can later restore. Windows only; macOS / Linux return an error pointing at platform-native alternatives.

**Windows parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `pid` | `integer` | required | Target process ID. |
| `window_id` | `integer` |  | Optional HWND. Defaults to pid's first visible top-level window. |






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |

**Example arguments**

```json
{"pid":1}
```

### `set_window_frame`

Set one exact top-level window's frame in the desktop-coordinate space reported by list_windows and verify the resulting geometry through an independent readback.

Effect: mutating, idempotent. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `height` | `number` | required | New height, in the same units as list_windows bounds. Minimum: 1. |
| `pid` | `integer` | required | Process ID that owns the window. Minimum: 1. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |
| `width` | `number` | required | New width, in the same units as list_windows bounds. Minimum: 1. |
| `window_id` | `integer` | required | Window ID from list_windows. Minimum: 1. |
| `x` | `number` | required | New left edge in the desktop coordinate space reported by list_windows. |
| `y` | `number` | required | New top edge in the desktop coordinate space reported by list_windows. |

**Example arguments**

```json
{"pid":1,"window_id":1,"x":100,"y":200,"width":1,"height":1}
```

### `invoke_menu`

Resolve an exact application-menu path one live native level at a time and normally invoke its final item through accessibility APIs. Missing, ambiguous, structurally mismatched, and other disabled segments fail closed; this tool never falls back to pixels. On macOS, a disabled Save (⌘S) in a background document window with a known document path is saved through the app’s scripting interface using Apple Events instead, without activating the app. This requires per-app Automation consent and may show macOS’s first-use consent prompt; denied permission refuses the save. Menu paths and refusals: `get_guide({topic:"menus"})`.

Effect: destructive. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `delivery_mode` | `"background" \| "foreground"` |  | `background` (default) never takes the user's keyboard or pointer and refuses with `background_unavailable` when the item can only be reached by opening a menu. `foreground` is the explicit escalation that may activate the window and open menus. Linux honors it; macOS and Windows accept it and keep their existing menu behavior. |
| `path` | `string[]` | required | Menu labels from the top-level menu to the item, e.g. `["File", "Save As..."]` (1 to 16 labels). Items: 1 to 16. |
| `pid` | `integer` | required | Process ID of the application that owns the menu. Minimum: 1. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |
| `window_id` | `integer` | required | Window ID from list_windows whose menu is invoked. Minimum: 1. |

**Example arguments**

```json
{"pid":1,"window_id":1,"path":["<path>"]}
```

### `debug_window_info`

Diagnostic: dump everything cua-driver sees about a pid's top-level windows from the daemon's session perspective. Returns window class names, owning .exe basename + path, and, when CUIAutomation succeeds, the focused UIA element with the list of patterns it supports (ValuePattern, InvokePattern, TextPattern, TogglePattern, etc.). Used to design / debug input routing for XAML / UWP / WinUI3 targets; see CUA-543.

Effect: read-only, idempotent. Platforms: Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `pid` | `integer` | required | PID of the process to inspect. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |

**Example arguments**

```json
{"pid":1}
```

## Window state tools

Screenshots, accessibility trees, verification and visual regions of a window.

### `get_window_state`

Effect: read-only. Platforms: macOS, Linux, Windows.




**macOS**



Snapshot a window: the accessibility tree plus a screenshot. By default the tree is ONE compact Markdown rendering (`tree_format:"markdown"`): a row `[N]` is addressed with `element_token` `<snapshot_id>:N`, where `snapshot_id` is in the response header and in structuredContent. `tree_format:"elements"` returns the structured `elements` array instead (`element_index`, `element_token`, `role`, `label`, `value`, `actions`, `url` on links, `frame`, `parent_index`, `depth`); `"both"` returns both (about twice the size). Pass the token to click, type_text, press_key, etc.

START NARROW: a read walks at most 250 nodes by default (or the saved `get_window_state.max_elements` from `set_config`; `get_config` shows it) and says `Tree truncated at max_elements=…` (`truncated:true`) when it stops; raise `max_elements`, or use `query` (case-insensitive substring, `a|b` for either; matching rows plus ancestors, or a `0 of N elements match` line) and `max_depth`. Indices and tokens stay valid for the whole snapshot. `verbose:true` adds `_note` and the full `background_input` report; `full_output:true` restores the previous full response (both representations, all metadata, ≤2 000 nodes).

DIFF READS (use them for every re-read after acting): `since:"latest"`, or `since:<snapshot_id>` from an earlier read of the same window, returns only what changed: `+` added, `~` changed, `-` removed rows (removed ids are the old snapshot's), a `reindexed:` line if indices shifted, or `no change since …; focused element is …`. The response carries a NEW snapshot_id: use it in tokens. An unknown, expired, other-window or differently-scoped (query/max_elements/max_depth) `since` falls back to a full read; `since_status` says why.

A new snapshot of the same (pid, window_id) replaces this session's previous one and stales its tokens (`invalidated_snapshot_ids`); another session's read leaves them valid. `include_screenshot:false` returns the tree only and keeps the last screenshot's pixel frame while the window keeps its size; `include_accessibility_tree:false` returns only the screenshot and keeps the current snapshot's rows and tokens valid (use it, not `max_elements:1`, when you just need to look); adding `display_only:true` (live previews) also leaves the pixel frame alone. The tree can lie on some surfaces (Electron, Catalyst, virtualized rows with `h:1` frames): cross-check the screenshot, and use pixel x,y at action time only for elements missing from the tree.

Refusals: `window_id_not_found`; `window_owner_pid_mismatch` names the real `owner_pid` (sandboxed Open/Save panels belong to a panel service). `degraded_reason` `ax_window_unresolved` or `ax_app_launching` (the latter with `truncation_reason: app_lookup_timeout`) means an empty tree: re-snapshot, or act with `delivery_mode:"foreground"`. `degraded_reason` `screen_locked` means the screen saver, display sleep or a lock hid every window from accessibility: wake and unlock the Mac, then re-snapshot; foreground input would reach the lock screen. `px_frame_mismatch` / `px_capture_unavailable` omit the unprovable screenshot; the AX payload stays valid.

**macOS parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `include_accessibility_tree` | `boolean` |  | Default true. False skips the AX walk and returns the screenshot plus window metadata. Both this and include_screenshot false is an error. |
| `include_screenshot` | `boolean` |  | Default true. False returns the tree only (saves image tokens and latency); screenshot_out_file still forces a capture. |
| `max_depth` | `integer` |  | Cap on walk depth. Default 25, or the saved get_window_state.max_depth (25 with query or full_output:true). Minimum: 1. |
| `max_dimension` | `integer` |  | Optional cap on the returned screenshot's long edge, in pixels (aspect ratio preserved): the cheap path for a small preview / thumbnail. Applied on top of the session/global max_image_dimension ceiling; the tighter of the two wins. Omit for the configured default. Minimum: 1. |
| `max_elements` | `integer` |  | Cap on AX nodes walked (depth-first; markdown and elements truncate together). Default 250, or the saved get_window_state.max_elements (2 000 with full_output:true); the response states when the tree was cut. With query it caps the rows that match instead (default 2 000): rows that do not match cost nothing, and timeout_ms bounds the search. Minimum: 1. |
| `max_image_dimension` | `integer` |  | Per-call override for the returned screenshot's long edge in pixels. An explicit value wins over the session/global setting; 0 returns native resolution. Omit to preserve configured behavior. Minimum: 0. |
| `pid` | `integer` | required | Target process ID. |
| `query` | `string` |  | Case-insensitive substring filter; `a\|b` matches rows containing either. Returns matching rows plus ancestors, or says `0 of N elements match` when none does; element_index values are not renumbered. Try this before a full read. |
| `screenshot_format` | `"png" \| "jpeg"` |  | Encoding of the returned screenshot. Default "png". "jpeg" is smaller, drops alpha, and mints no capture_id (capture_id-bound tools need a PNG read); pixel coordinates are unchanged. |
| `screenshot_out_file` | `string` |  | When set, write the screenshot (PNG, or JPEG with screenshot_format:"jpeg") to this file path (~ expanded) instead of embedding base64 in the response. The structured output will contain screenshot_file_path instead. |
| `screenshot_quality` | `integer` |  | JPEG quality, 1-95, with screenshot_format:"jpeg" only. Default 85. Range: 1 to 95. |
| `window_id` | `integer` | required | Target window ID from list_windows. |






**Linux**



Walk a running app's AT-SPI tree and return it ONCE, as compact Markdown by default (`tree_format:"markdown"`). Every actionable element is tagged `[N]` (an element_index); its element_token is `<snapshot_id>:N`, where `snapshot_id` is printed in the response header and returned in structuredContent. Pass `tree_format:"elements"` for the structured `elements` array instead (explicit `element_token`, `role`, `label`, `value`, `enabled`, `selected`, `actions`, `frame: {x,y,w,h}` when AT-SPI reports usable bounds, `parent_index`, `depth`), or `"both"` for both (about twice the size). Set `query` to project the tree to matching rows plus their ancestor chain while preserving original indices; `total_element_count` reports the complete snapshot.

Size: a read is bounded by default (`max_elements` 250 actionable nodes, or the saved `get_window_state.max_elements` from `set_config`; `get_config` shows it). When the walk stops at that budget the response says `Tree truncated at max_elements=…` and `truncated: true`; pass a larger `max_elements`, or `query` / `max_depth`, to reach the rest. `_note` is omitted unless `verbose:true`. `full_output:true` restores the previous full response: both representations, all metadata, and the walker's own limits (≤5 000 nodes).

DIFF READS: pass `since: <snapshot_id>` from an earlier read of the same window to get only what changed: `+` added rows, `~` changed rows, `-` removed rows (their ids are the old snapshot's), or `no change since …`. Rows not listed keep their previous `[N]` unless a `reindexed:` line says otherwise. The response carries a NEW snapshot_id: use it in element_tokens. An unknown, expired, other-window or differently-scoped (query/max_elements/max_depth) `since` falls back to a full read and `since_status` says why. The focused element is not reported on Linux yet.

Always returns BOTH the element tree AND a screenshot: ground on both and cross-check (the tree lies on some surfaces). Choose the modality at ACTION time: an element ax action (element_token → accessibility rung) or an element px action (x,y → pixel rung off this screenshot). capture_mode is deprecated and ignored. On Wayland, where output capture cannot prove the requested surface's identity, the truthful tree is returned without a screenshot and `screenshot_error.code` is `surface_identity_unproven`.

The mirror image: pass `include_accessibility_tree:false` to SKIP the AT-SPI walk entirely and return just the screenshot plus window metadata (window_bounds, app_name, window_title); the capture-only path for a live window preview / picture-in-picture. Setting BOTH `include_accessibility_tree:false` and `include_screenshot:false` is an error. Optional `max_dimension` caps the returned screenshot's long edge in pixels for a cheap thumbnail.

Optional `max_elements` / `max_depth` bound the AT-SPI walk (Electron / large web apps produce 10k+ element trees). Markdown and structured elements are truncated identically. Default: `max_elements` 250, or the saved `get_window_state.max_elements` / `get_window_state.max_depth`.

TIME BUDGET: `timeout_ms` (default 1000) bounds the whole AT-SPI walk. When omitted, a window's first snapshot gets a 2000 ms cold-start budget so Chromium/Electron can finish publishing its initial tree. Explicit values are always honored. Large apps (LibreOffice, GIMP, file managers) can exceed the budget; the call then returns the PARTIAL tree with `truncated: true`, `truncation_reason`, `nodes_visited`/`nodes_pending` and `elements_complete: false`. Every element listed is real and clickable; elements after the cut are simply missing. Retry with a larger `timeout_ms` (e.g. 5000) or narrow with `query`/`max_depth` when the element you need is absent.

SCREENSHOT SCALE: the screenshot is delivered at or below 1.15 megapixels (long edge &lt;= max_image_dimension, 1568 by default), because larger images are downsized before a model reads them and its pixel coordinates would then be uniformly short. Element `screenshot_frame`s and x/y for the pointer tools are pixels of the delivered screenshot (`frame` stays in screen coordinates, as on every platform); `frame_scale` &lt; 1 reports the downsizing. An explicit per-call `max_image_dimension` (0 = native) replaces this cap.

POPUP MENUS: a context menu / popover / combo list is an override-redirect window that list_windows never shows. A click or right_click that opened one names it in its result (`popup: {window_id, bounds, title}`); pass that window_id here to walk the popup's own AT-SPI toplevel so its menu items get element indices (then click them by element_token). Omitting window_id while a popup of this pid is open walks that popup.

**Linux parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `include_accessibility_tree` | `boolean` |  | Default true: walk the AT-SPI tree and return it (per `tree_format`) alongside the screenshot. Set false to SKIP the AT-SPI walk entirely and return just the screenshot plus window metadata (window_bounds, app_name, window_title): the capture-only path for a live window preview / picture-in-picture. Mirrors include_screenshot. Setting BOTH include_accessibility_tree:false AND include_screenshot:false is an error (nothing to return). |
| `include_screenshot` | `boolean` |  | Default true: returns a grounding screenshot alongside the tree. Set false to skip the grab and return tree only (the cheap path for re-indexing before an element ax action). |
| `max_depth` | `integer` |  | Cap on the AT-SPI tree walk depth. Anonymous panel/section/filler/grouping/scroll pane wrappers (no name, description, value or action, such as Electron's nested divs) do not count toward it. Omit for the default (uncapped, or the saved get_window_state.max_depth on a read without query or full_output). Lower for deeply nested apps. Minimum: 1. |
| `max_dimension` | `integer` |  | Legacy optional cap on the returned screenshot's long edge. Applied on top of the configured max_image_dimension ceiling when max_image_dimension is omitted. Minimum: 1. |
| `max_elements` | `integer` |  | Cap on total AT-SPI nodes walked. Default 250, or the saved get_window_state.max_elements (5 000 with full_output:true); the response states when the tree was cut. Raise it to read further into a large window. With query it caps the rows that match instead (default 5 000): rows that do not match cost nothing, and timeout_ms bounds the search. Minimum: 1. |
| `max_image_dimension` | `integer` |  | Per-call long-edge override. This value wins over configured and legacy limits; 0 returns native-resolution PNG bytes. Omit to preserve configured behavior. Minimum: 0. |
| `pid` | `integer` | required | Process ID that owns the window. |
| `query` | `string` |  | Optional case-insensitive substring; `a\|b` matches either. Projects both tree_markdown and structured elements to matches plus ancestors while preserving original indices. Compare total_element_count with returned_element_count. A query that matches nothing says `0 of N elements match`. |
| `screenshot_out_file` | `string` |  | When set, write the PNG to this file path (~ expanded) instead of embedding base64 in the response. The structured output carries screenshot_file_path instead. |
| `window_id` | `integer` |  | Native window identifier from list_windows, or the `popup.window_id` a click / right_click result named (an open context menu / popover; its menu items then get element indices). Omitted: the pid's open popup menu when one is mapped, else its focused / active / largest window. |






**Windows**



Walk a running app's UIA tree and return it ONCE, as compact Markdown by default (`tree_format:"markdown"`). Every actionable element is tagged `[N]` (an element_index); its element_token is `<snapshot_id>:N`, where `snapshot_id` is printed in the response header and returned in structuredContent. Pass `tree_format:"elements"` for the structured `elements` array instead (explicit `element_token`, `frame`, `parent_index`, `value`, `actions` per row), or `"both"` for both (about twice the size). `Edit` elements carry `is_password` (`true` for a password field), and the Markdown row marks a password field with `password`.

Size: a read is bounded by default (`max_elements` 250, or the saved `get_window_state.max_elements` from `set_config`; `get_config` shows it). When the walk stops at that budget the response says `Tree truncated at max_elements=…` and `truncated: true`; pass a larger `max_elements`, or `query` / `max_depth`, to reach the rest. `_note` is omitted unless `verbose:true`. `full_output:true` restores the previous full response: both representations, all metadata, and the platform's walk limits (≤5 000 elements, depth ≤25).

DIFF READS: pass `since: <snapshot_id>` from an earlier read of the same window to get only what changed: `+` added rows, `~` changed rows, `-` removed rows (their ids are the old snapshot's), or `no change since …`. Rows not listed keep their previous `[N]` unless a `reindexed:` line says otherwise. The response carries a NEW snapshot_id: use it in element_tokens. An unknown, expired, other-window or differently-scoped (query/max_elements/max_depth) `since` falls back to a full read and `since_status` says why. The focused element is not reported on Windows yet.

INVARIANT: call `get_window_state` once per turn per (pid, window_id) before any element action against that window. This session's next snapshot of the same (pid, window_id) replaces this one, stales its element tokens, and lists the replaced ids in `invalidated_snapshot_ids`. A screenshot-only read (`include_accessibility_tree:false`) keeps the current snapshot's rows and tokens valid, and `display_only:true` also leaves its pixel frame alone.

The UIA tree walked is the window's tree (HWND-scoped); the screenshot and window bounds reported come from the same `window_id`. This is the source of truth for which window the caller intends to reason about: the driver never picks a window implicitly.

`window_id` MUST belong to `pid`; the call returns `isError: true` otherwise. The driver does not auto-fall-back to a different window.

Set `query` to a case-insensitive substring (`a|b` for either) to project the tree to matching rows plus their ancestor chain, or to a `0 of N elements match` line when none matches. Original element indices are preserved. `total_element_count` reports the unprojected walked snapshot; `returned_element_count` reports the projection. `elements_complete` describes the underlying walk and is unaffected by query projection.

Always returns BOTH the element tree AND a screenshot: ground on both and cross-check (the tree lies on some surfaces). Choose the modality at ACTION time: an element ax action (element_token → accessibility rung) or an element px action (x,y → pixel rung off this screenshot). capture_mode is deprecated and ignored.

The mirror image: pass `include_accessibility_tree:false` to SKIP the UIA walk entirely and return just the screenshot plus window metadata (window_bounds, app_name, window_title); the capture-only path for a live window preview / picture-in-picture. Setting BOTH `include_accessibility_tree:false` and `include_screenshot:false` is an error. Optional `max_image_dimension` overrides the configured screenshot long-edge limit for this call; pass 0 for native resolution. Legacy `max_dimension` remains a cap on the configured limit.

COORDINATES: x/y for the pointer tools are pixels of the delivered screenshot, top-left origin. In the `elements` array, `frame` is the element's rectangle in screen coordinates (the `scope:"desktop"` space) and `screenshot_frame` is the same rectangle in screenshot pixels: click the centre of `screenshot_frame`, never of `frame`, or the click lands offset by the window's screen position and any downsizing. `frame_scale` &lt; 1 reports that the screenshot was downsized from the captured window.

Uses `IUIAutomationCacheRequest` to batch-fetch all element properties in a single COM call (Chrome's ~5000-element tree returns in ~2-3s instead of timing out at 4s with per-property RPCs).

Optional `max_elements` / `max_depth` bound the UIA walk (Electron / large web apps produce 10k+ element trees). Markdown and structured elements are truncated identically. `elements_complete` is false when a bound skips a node or subtree; ending exactly at a bound remains complete. Default: `max_elements` 250, depth ≤25, or the saved `get_window_state.max_elements` / `get_window_state.max_depth`.

CHROMIUM COVERAGE: a browser-owned permission bubble can be composited outside the requested native window. Chromium-family snapshots therefore describe this limit in structuredContent.capture_coverage. After a verified ineffective window action, take a fresh get_desktop_state snapshot, act explicitly in desktop scope if needed, then verify with another fresh desktop snapshot. This is separate from page JavaScript dialogs, which remain on browser_dialog.

Windows requires no special permissions.

**Windows parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `include_accessibility_tree` | `boolean` |  | Default true: walk the UIA tree and return it (per `tree_format`) alongside the screenshot. Set false to SKIP the UIA walk entirely and return just the screenshot plus window metadata (window_bounds, app_name, window_title): the capture-only path for a live window preview / picture-in-picture. Mirrors include_screenshot. Setting BOTH include_accessibility_tree:false AND include_screenshot:false is an error (nothing to return). |
| `include_screenshot` | `boolean` |  | Default true: returns a grounding screenshot alongside the tree. Set false to skip the grab and return tree only (the cheap path for re-indexing before an element ax action). |
| `max_depth` | `integer` |  | Cap on the UIA-tree walk depth. Anonymous Group/Pane/Custom wrappers (no name, value, automation id, help or action, such as Electron's nested divs) do not count toward it; the raw depth stays capped at 25. Omit for the default (25, or the saved get_window_state.max_depth on a read without query or full_output). Lower for deep menu / Electron trees. Minimum: 1. |
| `max_dimension` | `integer` |  | Legacy optional cap on the returned screenshot's long edge, in pixels (aspect ratio preserved). Applied on top of the configured max_image_dimension ceiling when max_image_dimension is omitted; the tighter wins. Minimum: 1. |
| `max_elements` | `integer` |  | Cap on the total number of UIA nodes walked. Truncates depth-first; markdown and structured elements truncate together. Default 250, or the saved get_window_state.max_elements (5 000 with full_output:true); the response states when the tree was cut. Raise it to read further into a large window. With query it caps the rows that match instead (default 5 000): rows that do not match cost nothing, and timeout_ms bounds the search. Minimum: 1. |
| `max_image_dimension` | `integer` |  | Per-call long-edge limit for the returned screenshot, in pixels (aspect ratio preserved). Explicit values override configured behavior; 0 returns native resolution. Omit to preserve the configured default. Minimum: 0. |
| `pid` | `integer` | required | Process ID from `list_apps`. |
| `query` | `string` |  | Optional case-insensitive substring; `a\|b` matches either. Projects both tree_markdown and structured elements to matches plus ancestors while preserving original indices. Compare total_element_count with returned_element_count; elements_complete continues to describe the underlying unprojected walk. A query that matches nothing says `0 of N elements match`. |
| `screenshot_out_file` | `string` |  | When set, write the PNG to this file path instead of embedding base64 in the response. The structured output will contain `screenshot_file_path` instead. |
| `window_id` | `integer` | required | HWND of the target window. Must belong to `pid`. Enumerate via `list_windows` or read from `launch_app`'s `windows` array. |






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `capture_mode` | `"ax" \| "vision"` |  | DEPRECATED and ignored. get_window_state always returns BOTH the element tree and a screenshot: ground on both. The modality is chosen at action time by how you address the target: an element ax action (element_token) or an element px action (x,y). Any value (including the old "som"/"screenshot" aliases) is accepted but has no effect. |
| `display_only` | `boolean` |  | Default false. With include_accessibility_tree:false, returns pixels for display without registering an action capture or replacing the agent snapshot. The image cannot ground input actions. |
| `full_output` | `boolean` |  | Default false. Set true to restore the previous full response: both `elements` and `tree_markdown`, all metadata, and the platform's own walk limits unless max_elements / max_depth are passed. Does not combine with `since`. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |
| `since` | `string` |  | A `snapshot_id` from an earlier get_window_state of the same window, or "latest" for this window's most recent read with the same query/max_elements/max_depth. Use it on every re-read after acting. Returns only what changed against that snapshot: `+` added rows, `~` changed rows, `-` removed rows (removed ids are the old snapshot's), or `no change`. Falls back to a full read when the snapshot is unknown, expired, belongs to another window, or was read with a different query/max_elements/max_depth; `since_status` says which. The response still carries a NEW snapshot_id and its element_tokens; rows not listed keep their previous [N] unless a `reindexed:` line says otherwise. Every tree read also returns the window's `ui_tree_revision`: it stays the same while reads of the same view see the same rows, and grows when they change. Pass it as `ui_tree_revision` on an action to have the action refused with `stale_revision`, before any input, when a later read saw the tree change. |
| `timeout_ms` | `integer` | `1000` | Wall-clock budget in milliseconds for the accessibility-tree walk (default 1000, min 100, max 120000). Bounds the WHOLE walk. When the budget runs out the tool returns the PARTIAL tree it has, flagged with `truncated: true`, `truncation_reason`, `nodes_visited`, `nodes_pending` and `elements_complete: false`; retry with a larger value (e.g. 5000) or narrow with `query` / `max_depth`. Range: 100 to 120000. |
| `tree_format` | `"markdown" \| "elements" \| "both"` |  | Which tree representation to return. Default "markdown": the compact `tree_markdown` only, where a row `[N]` is addressed with element_token `<snapshot_id>:N`. "elements": the structured `elements` array only (per-element element_token, frame, parent_index, value), plus `observations`: display-only rows such as static text, with role, label, value and frame but no element_token, for reading and verify_state only. "both": the two together, as before; roughly doubles the size. |
| `verbose` | `boolean` |  | Default false. Set true to include the `_note` string and the full `background_input` capability report (macOS), which are omitted by default to save context. |

**Example arguments**

```json
{"pid":1,"window_id":1}
```

### `get_accessibility_tree`

Effect: read-only, idempotent. Platforms: macOS, Linux, Windows.




**macOS**



DEPRECATED, removed in the first release after 26 Nov 2026. Instead: list_windows and list_apps for what is open, and get_window_state for one window's accessibility tree. Return a lightweight snapshot of the desktop: running regular apps and on-screen visible windows with their bounds, z-order, and owner pid.

For the full AX subtree of a single window (with interactive element indices you can click by), use `get_window_state` instead: that's the heavy per-window tool. This one is a fast discovery read that needs no TCC grants.






**Linux**



DEPRECATED, removed in the first release after 26 Nov 2026. Instead: list_windows and list_apps for what is open, and get_window_state for one window's accessibility tree. Return a lightweight snapshot of the desktop: running processes and on-screen visible windows with their bounds and owner pid.

For the full AT-SPI subtree of a single window (with interactive element indices you can click by), use get_window_state instead: this is a fast discovery read.






**Windows**



DEPRECATED, removed in the first release after 26 Nov 2026. Instead: list_windows and list_apps for what is open, and get_window_state for one window's accessibility tree. Return a lightweight snapshot of the desktop: running processes and on-screen visible windows with their bounds and owner pid.

For the full UIA subtree of a single window (with interactive element indices you can click by), use get_window_state instead: this is a fast discovery read.






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |

### `verify_state`

Deterministically verify bounded predicates against one exact window. The driver evaluates structured window/accessibility state and may return the final screenshot as uninterpreted visual evidence for a multimodal caller. Predicate results are satisfied, unsatisfied, or unknown; unknown never implies success. Accessibility projections are conservative: absence remains unknown unless the observed search domain is proven exhaustive.

Effect: read-only. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `expect` | `object[]` | required | One to eight predicates, combined with logical AND. Items: 1 to 8. |
| `include_screenshot` | `boolean` |  | Return the final window screenshot as image content for a multimodal caller. The driver does not interpret that image. |
| `pid` | `integer` | required | Exact process whose window may be observed. Minimum: 1. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. This field never selects capture modality or authorization. |
| `stable_samples` | `integer` | `2` | Consecutive satisfied samples required before returning success. Range: 1 to 5. |
| `timeout_ms` | `integer` | `5000` | Bounded wait. Zero performs one sample. Range: 0 to 10000. |
| `window_id` | `integer` | required | Exact native window identifier. |

**Example arguments**

```json
{"pid":1,"window_id":1,"expect":[{}]}
```

### `parse_visual_regions`

Parse one immutable registered capture into model-neutral text and icon regions.

Effect: read-only, idempotent. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `capture_id` | `string` | required | `capture_id` of a screenshot returned by get_window_state or get_desktop_state. |
| `options` | `object` | `{}` | Optional, model-neutral controls for one bounded parse. |
| `options.kinds` | `"text" \| "icon"[]` |  | Region kinds to return (`text`, `icon`). Omit for all kinds. Items: 1 to 2. |
| `options.max_regions` | `integer` |  | Return at most this many regions. Minimum: 1. |
| `options.min_confidence` | `number` |  | Drop regions below this confidence (0 to 1). Range: 0 to 1. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |

**Example arguments**

```json
{"capture_id":"<capture_id>"}
```

## Screen tools

The desktop, screen size, cursor position, zoomed crops and agent displays.

### `get_desktop_state`

Effect: read-only. Platforms: macOS, Linux, Windows.




**macOS**



Capture the full display. The long edge is capped at `max_image_dimension` (the configured default unless given); pixels of the returned image map back to the screen through its capture. Use its PNG as the coordinate source for actions whose target is &#123;kind:"desktop",display_id:"primary"&#125;. Returns the true screen size and backing scale factor. Vision-only: no AX tree walk.






**Linux**



Capture the full display in the desktop action coordinate frame. Use the returned PNG directly as the coordinate source for actions whose target is &#123;kind:"desktop",display_id:"primary"&#125;. No AT-SPI walk.






**Windows**



Capture the full display in true screen pixels, full size unless `max_image_dimension` caps it. Use its PNG as the coordinate source for actions whose target is &#123;kind:"desktop",display_id:"primary"&#125;. Returns the true screen size. Vision-only: no UIA tree walk.






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `max_image_dimension` | `integer` |  | Optional long-edge cap for the returned PNG, in pixels (aspect ratio preserved). Omitted or 0 returns the full-size capture. When the cap downsizes the image, the response reports `screenshot_original_width/height`, and x/y read off it for this session's later scope:"desktop" actions (or passed with its `capture_id`) are mapped back to the full-size frame automatically. Minimum: 0. |
| `screenshot_out_file` | `string` |  | Write PNG here instead of base64. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |

### `get_screen_size`

Effect: read-only, idempotent. Platforms: macOS, Linux, Windows.




**macOS**



Return the logical size of the main display in points plus its backing scale factor. Agents click in points; Retina displays have scale_factor 2.0. Requires no TCC permissions.






**Linux**



Return the logical size of the main display in points plus its backing scale factor. Agents click in points; Retina displays have scale_factor 2.0. Requires no TCC permissions.






**Windows**



Return the size of the main display in physical pixels plus its display scale factor. On Windows, screenshots and pixel clicks use this same physical-pixel coordinate space. Requires no special permissions.






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |

### `get_cursor_position`

Return the current mouse cursor position in screen points (origin top-left).

Effect: read-only, idempotent. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |

### `zoom`

Effect: read-only, idempotent. Platforms: macOS, Linux, Windows.




**macOS**



Capture a cropped JPEG of a window region (x1,y1)–(x2,y2) in screenshot pixel coordinates, with 20% padding added on each side. The output image is at most 500 px wide. Corners, not a size: x1,y1 is the top-left and x2,y2 the bottom-right (x,y,width,height is also accepted and converted).

After a zoom, pass `from_zoom=true` to click/type_text to auto-translate coordinates back to full-window space. Coordinate actions return `screenshot_context_missing` when no current snapshot contains a screenshot owned by this session. `from_zoom` actions return `zoom_context_missing` when the zoom was never created or was replaced; call `get_window_state`, then `zoom`, again on the same connection.

**macOS parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `pid` | `integer` |  | Optional target pid. When omitted, the driver resolves the unique current snapshot for this session and window. |
| `window_id` | `integer` | required | CGWindowID from list_windows. |
| `x1` | `number` | required | Left edge of region in screenshot pixels. |
| `x2` | `number` | required | Right edge of region in screenshot pixels. |
| `y1` | `number` | required | Top edge of region in screenshot pixels. |
| `y2` | `number` | required | Bottom edge of region in screenshot pixels. |






**Linux**



Capture a cropped JPEG of a window region (x1,y1)–(x2,y2) in screenshot pixels, with 20% padding. Output is at most 500 px wide. Corners, not a size: x1,y1 is the top-left and x2,y2 the bottom-right (x,y,width,height is also accepted and converted).

After a zoom, pass from_zoom=true to click/type_text to auto-translate coordinates back to full-window space. Coordinate actions return `screenshot_context_missing` when no current snapshot contains a screenshot owned by this session. `from_zoom` actions return `zoom_context_missing` when the zoom was never created or was replaced; call `get_window_state`, then `zoom`, again on the same connection.

**Linux parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `pid` | `integer` |  | Optional target pid. When omitted, the driver resolves the unique current snapshot for this session and window. |
| `window_id` | `integer` | required | Window id of the window captured by get_window_state. |
| `x1` | `number` | required | Left edge of the region in window-local screenshot pixels. |
| `x2` | `number` | required | Right edge of the region in window-local screenshot pixels. |
| `y1` | `number` | required | Top edge of the region in window-local screenshot pixels. |
| `y2` | `number` | required | Bottom edge of the region in window-local screenshot pixels. |






**Windows**



Zoom into a rectangular region of a window screenshot at full (native) resolution. Use this when `get_window_state` returned a resized image and you need to read small text, identify icons, or verify UI details.

Corners, not a size: x1,y1 is the top-left and x2,y2 the bottom-right (x,y,width,height is also accepted and converted). Coordinates `x1, y1, x2, y2` are in the same pixel space as the screenshot returned by `get_window_state` (i.e. the resized image if `max_image_dimension` is active). The maximum zoom region width is 500 px in scaled-image coordinates.

A 20% padding is automatically added on every side of the requested region so the target remains visible even if the caller's coordinates are slightly off.

After a zoom, pass `from_zoom=true` to click/type_text to auto-translate coordinates back to full-window space. Coordinate actions return `screenshot_context_missing` when no current snapshot contains a screenshot owned by this session. `from_zoom` actions return `zoom_context_missing` when the zoom was never created or was replaced; call `get_window_state`, then `zoom`, again on the same connection.

Windows-specific: `window_id` is the canonical addressing field (HWND). `pid` is preferred when available; otherwise the driver resolves the unique current snapshot owned by this session and window.

**Windows parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `pid` | `integer` |  | Optional target process ID. When omitted, the unique current snapshot for this session and HWND is used. |
| `window_id` | `integer` | required | HWND of the target window. |
| `x1` | `number` | required | Left edge of the region (resized-image pixels). |
| `x2` | `number` | required | Right edge of the region (resized-image pixels). |
| `y1` | `number` | required | Top edge of the region (resized-image pixels). |
| `y2` | `number` | required | Bottom edge of the region (resized-image pixels). |






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |

**Example arguments**

```json
{"window_id":1,"x1":100,"y1":200,"x2":100,"y2":200}
```

### `agent_display`

Create, list or remove a virtual display the agent works on, so app windows can be moved off the user's screen with set_window_frame (use the returned x, y, width, height as the target area; screenshots of a virtual display are 1:1, not Retina). `create` adds an extra display of width x height pixels owned by the calling session, removed by `remove`, when that session ends or idles out, or when the daemon exits; `list` returns the displays this daemon created; `remove` needs a display_id. Requires no TCC permissions.

Effect: mutating. Platforms: macOS.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `action` | `"create" \| "list" \| "remove"` | required | create a display, list this daemon's displays, or remove one. |
| `display_id` | `integer` |  | remove: id returned by create or list. |
| `height` | `integer` |  | create: pixels, default 1080. |
| `name` | `string` |  | create: display name, default "Agent Desktop". |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |
| `width` | `integer` |  | create: pixels, default 1920. |

**Example arguments**

```json
{"action":"create"}
```

## Session tools

Start, inspect and end lifecycle sessions.

### `start_session`

Optionally create or return a lifecycle session before acting. For multi-call work, prefer a short public `session` label and repeat it on every call that accepts it; an omitted value uses the authenticated transport lease's implicit session instead. This tool is optional because an ordinary action can create or reuse a named run directly. Use it to set the initial cursor theme before acting or to revive a public name after it has ended; ordinary actions never revive ended names. `capture_scope` is deprecated compatibility input; new callers select window or desktop modality per action. Idempotent.

Effect: mutating, idempotent. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `capture_scope` | `"auto" \| "window" \| "desktop"` |  | Deprecated compatibility policy. New callers select window or desktop modality on each action instead of storing it on the session. |
| `cursor_badge` | `object` |  | Optional initial cursor badge settings. The host applies them before the cursor is first made visible. Omitted fields keep the session's current value; a new session shows its label. A later `set_agent_cursor_badge` call wins. |
| `cursor_badge.show_session_label` | `boolean` |  | `false` hides the session label text beneath the cursor, including its initial and hover reveals. The cursor and its delivery and target chips still show. Omit to keep the current value (`true` for a new session). |
| `cursor_motion` | `object` |  | Optional initial cursor motion (style, timing, effects and tuning). The host applies it before the cursor is first made visible. A later `set_agent_cursor_motion` call wins; this wins over the saved default (`cursor.motion.*` in the driver config) and the built-in `signature_arc`. Reduced motion always wins. |
| `cursor_motion.arc_flow` | `number` |  | Added to the arc asymmetry of `signature_arc`, `spring_settle` and `comet_swoop`: positive moves the apex toward the destination. Clamped to -1..1 (default 0). |
| `cursor_motion.arc_size` | `number` |  | Scales the arc of `signature_arc`, `spring_settle` and `comet_swoop`: 0.25 (default) keeps the style's arc, 0 is a straight line, 0.5 doubles it. Clamped to 0..1. |
| `cursor_motion.dwell_after_click_ms` | `number` |  | Pause after a click animation, in milliseconds. Clamped to 0..5000 (default 80). |
| `cursor_motion.effects` | `object` |  | Turn effects on or off. Omit a field to keep it; `"default"` restores the style default. |
| `cursor_motion.end_handle` | `number` |  | Arc control-point offset from the end, as a fraction of the distance, for `signature_arc`, `spring_settle` and `comet_swoop`. Clamped to 0..1 (default 0.3). |
| `cursor_motion.glide_duration_ms` | `number` |  | Move duration in milliseconds for `fixed` timing (1430 ms when 0, the default). A nonzero value with `native` or the default `steady` timing also fixes the duration. Clamped to 0..5000. |
| `cursor_motion.idle_hide_ms` | `number` |  | Hide the cursor after this many idle milliseconds; 0 never hides it. Clamped to 0..60000 (default 15000). |
| `cursor_motion.spring` | `number` |  | Arrival spring damping for `classic`: 1 is critically damped, 0.3 is bouncy. Clamped to 0.3..1 (default 0.72). |
| `cursor_motion.start_handle` | `number` |  | Arc control-point offset from the start, as a fraction of the distance, for `signature_arc`, `spring_settle` and `comet_swoop`. Clamped to 0..1 (default 0.3). |
| `cursor_motion.style` | `"signature_arc" \| "spring_settle" \| "magnetic" \| "comet_swoop" \| "adaptive" \| "classic"` |  | Trajectory style. `signature_arc` (default) is one arc with a small follow-through; `spring_settle` lands with one soft bounce; `magnetic` is pulled into the target; `comet_swoop` is a wide arc with a short trail; `adaptive` picks a careful approach for small targets and a swoop for long moves; `classic` is the previous Dubins glide. When the theme's reduced motion is on, every move is a short straight glide with no effects. |
| `cursor_motion.timing` | `"native" \| "fitts" \| "fixed" \| "relaxed" \| "steady" \| "calm" \| "deliberate"` |  | `steady` (default) keeps the style's timing but makes every move take at least 600 ms, with a gentler ease; `relaxed` and `calm` do the same with a 450 or 750 ms floor. `native` uses the style's own timing; `fitts` scales the move time with distance and target size; `deliberate` is a slower Fitts curve (450..1300 ms); `fixed` uses glide_duration_ms (1430 ms when 0). |
| `cursor_motion.turn_radius` | `number` |  | Minimum turning radius of the `classic` glide path, in points; smaller turns tighter. Clamped to 1..1000 (default 80). |
| `cursor_theme` | `object` |  | Optional initial cursor theme. The host applies it before the cursor is first made visible, avoiding a flash of the default theme. |
| `cursor_theme.reduced_motion` | `"auto" \| "on" \| "off"` | `"auto"` |  |
| `cursor_theme.theme_id` | `string` |  |  |
| `session` | `string` |  | Optional stable public label for this run (e.g. "research-run-1"). When omitted, the authenticated transport lease's implicit session is created or returned. |

### `get_session`

Read content-free lifecycle, cursor, recording, and idle status for one session visible to this authenticated transport. Omit `session` to inspect its implicit session.

Effect: read-only, idempotent. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `session` | `string` |  | Optional public label. When omitted, inspect the caller's attached implicit session. |

### `list_sessions`

List content-free lifecycle summaries attached to this authenticated transport lease. It does not enumerate other callers' sessions.

Effect: read-only, idempotent. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `cursor` | `string` |  | Opaque continuation cursor returned by a previous call. |
| `limit` | `integer` |  | Maximum number of content-free summaries to return (default 50, max 100). Ordinary agent transports are scoped to their own lease. Minimum: 0. |

### `end_session`

End one visible lifecycle session and run its cursor, recording, configuration, and other cleanup hooks exactly once. Omit `session` to end the authenticated transport's implicit session. Idempotent.

Effect: destructive, idempotent. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `session` | `string` |  | Optional public label to end. When omitted, end the caller's attached implicit session. |


---

<!-- page 5 -->

**Страница 5. MCP tools — click and type** — <https://cua.ai/docs/cua-driver/reference/mcp-tools/click-and-type>

# Click and type

Clicks, typing, keys and shortcuts, element values and the clipboard.

> Agent discovery: use [the Cua documentation index](https://cua.ai/docs/llms.txt) to find related pages and their Markdown URLs.







| Tool | Description | Platforms |
| --- | --- | --- |
| [`click`](#click) | Click a target pid. | macOS, Linux, Windows |
| [`double_click`](#double_click) | Double-click at (x, y) or on an AX element identified by element_token. | macOS, Linux, Windows |
| [`right_click`](#right_click) | Right-click against a target pid. | macOS, Linux, Windows |
| [`type_text`](#type_text) | Insert text via `AXSetAttribute(kAXSelectedText)` into the element given by `element_token`, or the pid's focused element. | macOS, Linux, Windows |
| [`press_key`](#press_key) | Press and release one key. | macOS, Linux, Windows |
| [`hotkey`](#hotkey) | Press a key combination: e.g. | macOS, Linux, Windows |
| [`set_value`](#set_value) | Set an element's value by `element_token`. | macOS, Linux, Windows |
| [`clipboard_read`](#clipboard_read) | List available system clipboard types and optionally return privacy-sensitive plain text. | macOS, Linux, Windows |
| [`clipboard_write`](#clipboard_write) | Replace the system clipboard with exactly one value: plain text, an image from an absolute local path, or a file URL from an absolute local path. | macOS, Linux, Windows |

Served by `cua-driver mcp`; see [MCP tools](</docs/cua-driver/reference/mcp-tools>) for every tool.

## Click tool

Click by element or pixel.

### `click`

Effect: destructive. Platforms: macOS, Linux, Windows.




**macOS**



Click a target pid. Prefer `element_token` (from get_window_state): it identifies one snapshot element, works on backgrounded, minimized or off-Space windows, and moves no cursor or focus. Use `x, y` only for canvas / video / WebGL / custom-drawn surfaces missing from the AX tree.

- element_token: AX action path. Tokens are scoped to (pid, window_id) and stale once the window is snapshotted again.
- x, y: window-local pixels of the get_window_state screenshot, sent as CGEvent mouse events. Needs a visible window. `modifier` takes cmd/shift/option/ctrl.

`button` defaults to left; on the AX path "right" maps to AXShowMenu and "middle" falls back to a pixel click at the element center. `action`: press (default), show_menu, pick, confirm, cancel, open, show_alternate_ui, show_default_ui; an element listing showalternateui reveals its hover-only controls with show_alternate_ui, in the background and without the pointer. `from_zoom:true` translates zoom-image pixels after a `zoom` call. Pressing a popup button opens its menu and leaves it open until an item is chosen or it is dismissed; in the background the user's front window keeps key focus meanwhile. A press on a menu button or popup button returns once its menu is in the accessibility tree (waiting up to 1 s), so the next get_window_state lists the items. To choose an option in one call use `set_value`. In the background a web `<select>` (Chrome, Electron) is not opened, because its menu would raise the browser window: the click is refused with `select_menu_would_raise_window`; use `set_value`. Several known actions: one `run_steps` (`get_guide({topic:"batching"})`).

**macOS parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `action` | `string` |  | AX action: press (default), show_menu, pick, confirm, cancel, open, show_alternate_ui, show_default_ui; or an element's published custom_actions name or raw envelope. show_alternate_ui reveals hover-only controls on an element that lists it, without the pointer. |
| `button` | `"left" \| "right" \| "middle"` |  | Mouse button. Default left. |
| `capture_id` | `string` |  | Optional capture ID from get_window_state or get_desktop_state. With x,y it is consumed atomically; stale or mismatched captures are refused. |
| `count` | `integer` |  | Click count (pixel path only). Default 1. |
| `debug_image_out` | `string` |  | Write a screenshot with a crosshair at (x, y) to this path. Needs window_id; not with from_zoom. |
| `delivery_mode` | `"background" \| "foreground"` |  | Default "background" (no fronting). "foreground" briefly fronts the window, acts, then restores the prior app; needs window_id and is required for modified clicks. Escalate in order: AX element_token, background pixel, foreground, checking state between rungs; a click has no read-back except list-row selection. |
| `from_zoom` | `boolean` |  | x and y are in the last zoom image for this pid. |
| `modifier` | `string[]` |  | Modifier keys: cmd, shift, option/alt, ctrl. |
| `pid` | `integer` |  | Target process ID. Optional with element_token (it carries the pid). |
| `post_action_wait` | `"default" \| "none"` |  | "none" returns without waiting up to 300 ms for a new window, menu, dialog or foreground change; a change seen later is reported on the next action's result. |
| `scope` | `"window" \| "desktop"` |  | Default "window". "desktop": x,y with no pid/window_id are true screen pixels from get_desktop_state. |
| `window_id` | `integer` |  | Target window ID. Omit with element_token. |
| `x` | `number` |  | X in screenshot pixels (get_window_state PNG, or get_desktop_state PNG for a desktop target). |
| `y` | `number` |  | Y in screenshot pixels from the image selected by target. |






**Linux**



Click against a target pid. **Prefer `element_token` over pixel coordinates**: element_token works on backgrounded / hidden windows, surfaces a stable handle, and tells you what you're clicking via the cached AT-SPI element's role + label. Reach for `x, y` only when the target is a canvas / custom-drawn surface that doesn't appear in the AT-SPI tree.

Provide either (window_id + x/y) or (pid + element_token). x/y are WINDOW-LOCAL pixels of window_id (the get_window_state screenshot frame); a point outside the window is refused (point_outside_window) and every pixel result reports the resolved window_point / screen_point. Background delivery first resolves the accessible under the point and fires its action (the result says `hit: <role> "<name>" action=...`; a file / list item is selected through its container: `selected: ...`), else presses the real virtual pointer there. A click that opens a popup menu names it (`popup: {window_id, bounds}`): pass that window_id to get_window_state to index its items. The token is stale once the next get_window_state of the same window replaces its snapshot: re-snapshot every turn before clicking.

After a zoom call, pass from_zoom=true to auto-translate zoom-image coords back to full-window space.

`count`: 1 (default), 2 for a double-click, 3 for a triple-click (selects a line / paragraph in editors); one press train with real double-click cadence, in background and foreground alike; there is no separate triple_click tool.

button: "left" (default), "right", or "middle". Defaults to left so the field is fully back-compat. X11: routes through XSendEvent ButtonPress/Release with the matching button code. Native Wayland: only left-button is supported via the virtual-pointer protocol; right/middle return an error rather than silently degrading to left. `modifier` holds ctrl/shift/alt/super for the click on X11. Native Wayland refuses modified pointer clicks until its input protocol can carry keyboard modifier state. Several known actions: one `run_steps` (`get_guide({topic:"batching"})`).

**Linux parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `button` | `"left" \| "right" \| "middle"` |  | Mouse button. Default: "left" (legacy back-compat). X11: routed via ButtonPress/Release with the matching evdev code. Native Wayland: only left-button is supported via the virtual-pointer protocol; right/middle return an error. |
| `capture_id` | `string` |  | Optional one-shot binding to the exact PNG returned by get_window_state or get_desktop_state. When present, x/y are interpreted in that capture and admitted before native dispatch. |
| `coordinate_frame` | `"window" \| "desktop"` |  | Frame of x/y (and from_x/from_y/to_x/to_y). Default "window": window-local screenshot pixels as returned by get_window_state. "desktop": full-screen pixels as returned by get_desktop_state, translated to the target window. Passing scope:"desktop" together with pid/window_id means the same thing. |
| `count` | `integer` |  | Number of clicks in one press train: 1 (default), 2 = double-click, 3 = triple-click (line/paragraph selection). There is no separate triple_click tool: pass count: 3 here. Range: 1 to 3. |
| `cursor_id` | `string` |  | Optional multi-cursor instance id. Default: 'default'. |
| `delivery_mode` | `"background" \| "foreground"` | `"background"` | Input delivery mode. 'background' (default) never activates or raises the target window. On X11 it injects via XTEST / the XInput2 master pointer (no focus steal). On Wayland it goes through libei + xdg-desktop-portal, which injects to the compositor's input focus: Wayland's security model has no per-window background targeting, so a specific non-focused window cannot be aimed at; when no libei backend is available the tool returns a structured background_unavailable error. 'foreground' is the explicit escalation: activate the target (X11 _NET_ACTIVE_WINDOW; Wayland compositor activate), inject, then restore the prior active window; a brief focus swap unless the target was already active. Matches the macOS / Windows delivery_mode surface. |
| `from_zoom` | `boolean` |  | Set true after a zoom call to auto-translate zoom-image pixel coordinates back to full-window space. |
| `modifier` | `string[]` |  | Modifier keys held during the action: cmd, shift, option/alt, ctrl. |
| `pid` | `integer` |  | Target process ID. Required unless scope is "desktop" or element_token is supplied (the token carries the pid). |
| `scope` | `"window" \| "desktop"` | `"window"` | Coordinate frame (default "window"). Pass "desktop" with x,y and no pid/window_id for a screen-absolute click in get_desktop_state coordinates. |
| `window_id` | `integer` |  | Window id from list_windows. Required with x/y or element_index; optional with element_token (the token carries it). |
| `x` | `number` |  | Window-local pixel X of the target window's own get_window_state screenshot (0..screenshot_width). For get_desktop_state pixels pass scope:"desktop" (or coordinate_frame:"desktop"). |
| `y` | `number` |  | Window-local pixel Y of the target window's own get_window_state screenshot (0..screenshot_height); see x. |






**Windows**



Left-click against a target pid. **Prefer `element_token` over pixel coordinates**: element_token works on backgrounded / minimized / hidden / off-desktop windows, surfaces a stable handle that survives rebuilds, and tells you what you're clicking via the cached element's role + label. Reach for `x, y` only when the target is a canvas / video / WebGL / custom-drawn surface that doesn't appear in the UIA tree.

Two addressing modes:

- `element_token` (from the last `get_window_state` snapshot of that window): performs the UIA Invoke pattern on the cached element via PostMessage. No cursor move, no focus steal. Requires a prior `get_window_state(pid, window_id)` in this turn; the token is stale once the next snapshot of the same window replaces it.

- `x`, `y` (window-local screenshot pixels, top-left origin of the PNG returned by `get_window_state`). On `delivery_mode:"background"` (the default), cua-driver FIRST does a UIA hit-test at the resolved screen position: if the deepest invokable element under that point exposes `InvokePattern`, it's invoked through the accessibility channel; same background-safe path as the `element_token` mode, no foreground swap, no visible flash. **This makes pixel clicks on UWP / WinUI3 / Win11 packaged apps work flash-free out of the box**: agents should default to `delivery_mode:"background"` even on XAML hosts whose CoreInput dispatcher drops raw PostMessage. The PostMessage(WM_LBUTTONDOWN/UP) fallback only runs when the UIA hit-test misses (canvas / video / WebGL / custom-drawn surfaces with no UIA peer), and on those targets `delivery_mode:"background"` returns a structured `background_unavailable` error if PostMessage is known to drop too: at which point you switch to `delivery_mode:"foreground"`. **Always try the default `background` click first and let that error be your signal: do NOT pass `foreground` preemptively because the target 'looks like' GTK/Chromium/etc. The driver decides when background is impossible; a guessed foreground click needlessly steals the user's focus.** `count: 2` posts two down/up pairs for a double-click. Pixel clicks need a visible on-screen window to anchor the coordinate conversion (errors with `pid X has no on-screen window` otherwise).

Exactly one of `element_token` or (`x` AND `y`) must be provided. `pid` is required for window scope and omitted for desktop scope. After a `zoom` call, pass `from_zoom=true` to auto-translate zoom-image coords back to full-window space.

Windows-only convenience: `button: "left"|"right"|"middle"` switches the mouse button (Swift exposes right-click as a separate `right_click` tool). `action: "expand"` on an `element_token` opens the element through UIA ExpandCollapsePattern (the dropdown half of an MSAA split button); other actions use the default invoke. `debug_image_out` isn't supported yet. Several known actions: one `run_steps` (`get_guide({topic:"batching"})`).

**Windows parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `action` | `string` |  | Accessibility action for an element_token target. "expand" opens the element through UIA ExpandCollapsePattern, or clicks the dropdown half of an MSAA split button. Omit for the default invoke. |
| `button` | `"left" \| "right" \| "middle"` |  | Mouse button. Default "left". |
| `capture_id` | `string` |  | Optional ID from get_window_state or get_desktop_state. When present, x and y are admitted against that exact capture and the ID is consumed before native dispatch. |
| `count` | `integer` |  | Click count: 1 (single), 2 (double), 3 (triple). Default 1. Range: 1 to 3. |
| `delivery_mode` | `"background" \| "foreground"` |  | Input delivery mode. 'background' (default) never swaps foreground: it routes through UIA Invoke / PostMessage and the window is never raised. For targets whose input stack silently drops posted events (Chromium/Electron content, GTK buttons, VCL/LibreOffice accelerators) the tool returns a structured background_unavailable error rather than fronting. 'foreground' is the explicit escalation: a brief SetForegroundWindow swap + SendInput, restoring the prior foreground afterward. IMPORTANT: 'background' is not a hint to weigh; it is the mandatory first attempt. Do NOT pass 'foreground' preemptively because a target 'looks like' GTK/Chromium/Electron; the DRIVER decides when background is impossible and tells you so via a background_unavailable error (or a verified no-op). Only THEN re-issue the same action with 'foreground'. The lists above are the driver's detectors, not a checklist for you to front on a guess: fronting up-front needlessly steals the user's focus and is a bug, not a shortcut. Matches the macOS delivery_mode surface. |
| `from_zoom` | `boolean` |  | When true, x and y are pixel coordinates in the last `zoom` image for this pid. The driver maps them back to window coords. |
| `modifier` | `string[]` |  | Modifier keys held during the action: cmd, shift, option/alt, ctrl. |
| `pid` | `integer` |  | Target process ID for window scope. Optional with element_token (the token carries the pid). Omit with scope=desktop for screen-absolute coordinates from get_desktop_state. |
| `scope` | `"window" \| "desktop"` | `"window"` | Coordinate frame (default "window"). Pass "desktop" with x,y and no pid/window_id for a screen-absolute click in get_desktop_state coordinates. |
| `window_id` | `integer` |  | HWND of the target window. Omit when element_token is supplied (the token carries it). |
| `x` | `number` |  | X in window-local screenshot pixels: same space as the PNG get_window_state returns. Must be provided together with y. |
| `y` | `number` |  | Y in window-local screenshot pixels. Must be provided together with x. |






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `element_token` | `string` |  | Element handle `<snapshot_id>:<row>` from get_window_state: row `[11]` of snapshot s0000002a is "s0000002a:11". |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |
| `target` | `object` |  | Exact window (kind "window", with pid and window_id) or desktop (kind "desktop", with display_id). "primary" is the portable desktop target. |
| `target.display_id` | `string` |  |  |
| `target.kind` | `"window" \| "desktop"` |  |  |
| `target.pid` | `integer` |  | Minimum: 0. |
| `target.window_id` | `integer` |  | Minimum: 0. |
| `ui_tree_revision` | `integer` |  | The `ui_tree_revision` of the get_window_state read this action was planned from. The action is refused with `stale_revision`, before any input is delivered, when a later read of the same window saw the tree change or the driver has no revision for the window. It covers changes a read has observed: the driver does not watch the window between reads. Minimum: 0. |

## Double-click and right-click tools

Double-click and right-click by element or pixel.

### `double_click`

Effect: destructive. Platforms: macOS, Linux, Windows.




**macOS**



Double-click at (x, y) or on an AX element identified by element_token.

AX path (element_token provided): performs `AXOpen` when the element advertises it (Finder items, openable list rows/cells); otherwise resolves the element's on-screen center and falls back to a pixel double-click there.

Pixel path (x, y provided): two down/up pairs ~80 ms apart at the given coordinates.

**macOS parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `delivery_mode` | `"background" \| "foreground"` |  | Default "background": no fronting or focus steal. "foreground": briefly front the target, act, then restore the prior app; the last resort when background did not land. |
| `post_action_wait` | `"default" \| "none"` |  | "none" returns without waiting up to 300 ms for a new window, menu, dialog or foreground change; a change seen later is reported on the next action's result. |
| `window_id` | `integer` |  | CGWindowID. Omit when element_token is supplied (the token carries it). |
| `x` | `number` |  | Screen X coordinate (pixel path). |
| `y` | `number` |  | Screen Y coordinate (pixel path). |






**Linux**



Double-click at (x,y) or an element_token (AT-SPI bounds). Background delivery on X11 sends real button events from the session's virtual master pointer (path mpx_pointer); a point covered by another application's window is refused (target_occluded), one covered by this app's own dialog is retargeted to it (retargeted_to). No focus steal. Provide either (window_id + x/y) or (pid + element_token). After a zoom call, pass from_zoom=true to auto-translate zoom-image coords.

**Linux parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `coordinate_frame` | `"window" \| "desktop"` |  | Frame of x/y (and from_x/from_y/to_x/to_y). Default "window": window-local screenshot pixels as returned by get_window_state. "desktop": full-screen pixels as returned by get_desktop_state, translated to the target window. Passing scope:"desktop" together with pid/window_id means the same thing. |
| `cursor_id` | `string` |  | Optional multi-cursor instance id. Default: 'default'. |
| `delivery_mode` | `"background" \| "foreground"` | `"background"` | Input delivery mode. 'background' (default) never activates or raises the target window. On X11 it injects via XTEST / the XInput2 master pointer (no focus steal). On Wayland it goes through libei + xdg-desktop-portal, which injects to the compositor's input focus: Wayland's security model has no per-window background targeting, so a specific non-focused window cannot be aimed at; when no libei backend is available the tool returns a structured background_unavailable error. 'foreground' is the explicit escalation: activate the target (X11 _NET_ACTIVE_WINDOW; Wayland compositor activate), inject, then restore the prior active window; a brief focus swap unless the target was already active. Matches the macOS / Windows delivery_mode surface. |
| `from_zoom` | `boolean` |  | Set true after a zoom call to auto-translate zoom-image pixel coordinates back to full-window space. |
| `window_id` | `integer` |  | Window id from list_windows. Required with x/y or element_index; optional with element_token (the token carries it). |
| `x` | `number` |  | Window-local pixel X of the target window's own get_window_state screenshot (0..screenshot_width). For get_desktop_state pixels pass scope:"desktop" (or coordinate_frame:"desktop"). |
| `y` | `number` |  | Window-local pixel Y of the target window's own get_window_state screenshot (0..screenshot_height); see x. |






**Windows**



Double-click against a target pid. Two addressing modes:

- `element_token` (from the last `get_window_state` snapshot of that window): synthesizes a stamped pixel double-click at the element's cached on-screen center via PostMessage. (Windows has no AXOpen analogue; Swift's AXOpen-first path falls through to the same pixel recipe when the element doesn't advertise AXOpen, so the user-visible behavior matches.)

- `x`, `y` (window-local screenshot pixels, top-left origin of the PNG returned by `get_window_state`): posts two WM_LBUTTONDOWN/UP pairs in quick succession to the deepest child window at that point.

Exactly one of `element_token` or (`x` AND `y`) must be provided. `pid` is required with `x`, `y`; an `element_token` carries its own pid. The macOS-only `modifier` field is accepted for parity (no-op on Windows: PostMessage doesn't propagate modifier-key state).

**Windows parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `delivery_mode` | `"background" \| "foreground"` |  | Input delivery mode. 'background' (default) never swaps foreground: it routes through UIA Invoke / PostMessage and the window is never raised. For targets whose input stack silently drops posted events (Chromium/Electron content, GTK buttons, VCL/LibreOffice accelerators) the tool returns a structured background_unavailable error rather than fronting. 'foreground' is the explicit escalation: a brief SetForegroundWindow swap + SendInput, restoring the prior foreground afterward. IMPORTANT: 'background' is not a hint to weigh; it is the mandatory first attempt. Do NOT pass 'foreground' preemptively because a target 'looks like' GTK/Chromium/Electron; the DRIVER decides when background is impossible and tells you so via a background_unavailable error (or a verified no-op). Only THEN re-issue the same action with 'foreground'. The lists above are the driver's detectors, not a checklist for you to front on a guess: fronting up-front needlessly steals the user's focus and is a bug, not a shortcut. Matches the macOS delivery_mode surface. |
| `from_zoom` | `boolean` |  | After a zoom call, pass true to translate zoom-image coords back to window space. |
| `modifier` | `string[]` |  | Modifier keys held during the action: cmd, shift, option/alt, ctrl. |
| `window_id` | `integer` |  | HWND for the target window. Omit when element_token is supplied (the token carries it). |
| `x` | `number` |  | X in window-local screenshot pixels. Must be provided together with y. |
| `y` | `number` |  | Y in window-local screenshot pixels. Must be provided together with x. |






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `element_token` | `string` |  | Element handle `<snapshot_id>:<row>` from get_window_state: row `[11]` of snapshot s0000002a is "s0000002a:11". |
| `pid` | `integer` |  | Target process ID. Optional with element_token (the token carries the pid). |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |
| `ui_tree_revision` | `integer` |  | The `ui_tree_revision` of the get_window_state read this action was planned from. The action is refused with `stale_revision`, before any input is delivered, when a later read of the same window saw the tree change or the driver has no revision for the window. It covers changes a read has observed: the driver does not watch the window between reads. Minimum: 0. |

### `right_click`

Effect: destructive. Platforms: macOS, Linux, Windows.




**macOS**



Right-click against a target pid. Two addressing modes:

- `element_token` (from the last `get_window_state` snapshot): performs `AXShowMenu` on the cached element. Pure AX RPC, works on backgrounded / hidden windows, no cursor move or focus steal. Requires a prior `get_window_state(pid, window_id)` in this turn.

- `x`, `y`: synthesizes `rightMouseDown` / `rightMouseUp` CGEvent pair posted to the pid. Driver converts image-pixel → screen-point internally. `modifier` forces the CGEvent path (AX actions don't propagate modifier keys).

Exactly one of `element_token` or (`x` AND `y`) must be provided. `pid` is required with `x`, `y`; an `element_token` carries its own pid.

**macOS parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `delivery_mode` | `"background" \| "foreground"` |  | Default "background": no fronting or focus steal. "foreground": briefly front the target, act, then restore the prior app; the last resort when background did not land. |
| `modifier` | `string[]` |  | Modifier keys held during the right-click: cmd/shift/option/ctrl. Pixel path only. |
| `post_action_wait` | `"default" \| "none"` |  | "none" returns without waiting up to 300 ms for a new window, menu, dialog or foreground change; a change seen later is reported on the next action's result. |
| `window_id` | `integer` |  | CGWindowID. Omit when element_token is supplied (the token carries it). |
| `x` | `number` |  | X in window-local screenshot pixels. Must be provided together with y. |
| `y` | `number` |  | Y in window-local screenshot pixels. Must be provided together with x. |






**Linux**



Right-click at (x,y) or an element_token (AT-SPI bounds). Background delivery on X11 sends real button events from the session's virtual master pointer (path mpx_pointer); a point covered by another application's window is refused (target_occluded), one covered by this app's own dialog is retargeted to it (retargeted_to), one outside the window is refused (point_outside_window; x/y are window-local pixels, the result reports window_point / screen_point). No focus steal. When a context menu opens, the result names it (`popup: {window_id, bounds, title}`): call get_window_state(pid, window_id=&lt;that id&gt;) to index its menu items and click them by element_token. Provide either (window_id + x/y) or (pid + element_token). After a zoom call, pass from_zoom=true to auto-translate zoom-image coords.

**Linux parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `coordinate_frame` | `"window" \| "desktop"` |  | Frame of x/y (and from_x/from_y/to_x/to_y). Default "window": window-local screenshot pixels as returned by get_window_state. "desktop": full-screen pixels as returned by get_desktop_state, translated to the target window. Passing scope:"desktop" together with pid/window_id means the same thing. |
| `cursor_id` | `string` |  | Optional multi-cursor instance id. Default: 'default'. |
| `delivery_mode` | `"background" \| "foreground"` | `"background"` | Input delivery mode. 'background' (default) never activates or raises the target window. On X11 it injects via XTEST / the XInput2 master pointer (no focus steal). On Wayland it goes through libei + xdg-desktop-portal, which injects to the compositor's input focus: Wayland's security model has no per-window background targeting, so a specific non-focused window cannot be aimed at; when no libei backend is available the tool returns a structured background_unavailable error. 'foreground' is the explicit escalation: activate the target (X11 _NET_ACTIVE_WINDOW; Wayland compositor activate), inject, then restore the prior active window; a brief focus swap unless the target was already active. Matches the macOS / Windows delivery_mode surface. |
| `from_zoom` | `boolean` |  | Set true after a zoom call to auto-translate zoom-image pixel coordinates back to full-window space. |
| `modifier` | `string[]` |  | Modifier keys held during the action: cmd, shift, option/alt, ctrl. |
| `window_id` | `integer` |  | Window id from list_windows. Required with x/y or element_index; optional with element_token (the token carries it). |
| `x` | `number` |  | Window-local pixel X of the target window's own get_window_state screenshot (0..screenshot_width). For get_desktop_state pixels pass scope:"desktop" (or coordinate_frame:"desktop"). |
| `y` | `number` |  | Window-local pixel Y of the target window's own get_window_state screenshot (0..screenshot_height); see x. |






**Windows**



Right-click against a target pid. Two addressing modes:

- `element_token` (from the last `get_window_state` snapshot of that window): posts WM_RBUTTONDOWN/UP at the element's cached on-screen center via PostMessage. (Windows has no AXShowMenu analogue wired up yet; Swift's AX-action path falls through to the same pixel recipe on non-advertising elements, so user-visible behavior matches.)

- `x`, `y` (window-local screenshot pixels, top-left origin of the PNG returned by `get_window_state`): posts WM_RBUTTONDOWN/UP to the deepest child window at that point.

Exactly one of `element_token` or (`x` AND `y`) must be provided. `pid` is required with `x`, `y`; an `element_token` carries its own pid. `modifier` holds keys during delivery_mode:"foreground" via SendInput. Background right-clicks with modifiers return background_unavailable because PostMessage cannot carry live modifier-key state.

**Windows parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `delivery_mode` | `"background" \| "foreground"` |  | Input delivery mode. 'background' (default) never swaps foreground: it routes through UIA Invoke / PostMessage and the window is never raised. For targets whose input stack silently drops posted events (Chromium/Electron content, GTK buttons, VCL/LibreOffice accelerators) the tool returns a structured background_unavailable error rather than fronting. 'foreground' is the explicit escalation: a brief SetForegroundWindow swap + SendInput, restoring the prior foreground afterward. IMPORTANT: 'background' is not a hint to weigh; it is the mandatory first attempt. Do NOT pass 'foreground' preemptively because a target 'looks like' GTK/Chromium/Electron; the DRIVER decides when background is impossible and tells you so via a background_unavailable error (or a verified no-op). Only THEN re-issue the same action with 'foreground'. The lists above are the driver's detectors, not a checklist for you to front on a guess: fronting up-front needlessly steals the user's focus and is a bug, not a shortcut. Matches the macOS delivery_mode surface. |
| `from_zoom` | `boolean` |  | After a zoom call, pass true to translate zoom-image coords back to window space. |
| `modifier` | `string[]` |  | Modifier keys held during the action: cmd, shift, option/alt, ctrl. |
| `window_id` | `integer` |  | HWND for the target window. Omit when element_token is supplied (the token carries it). |
| `x` | `number` |  | X in window-local screenshot pixels. Must be provided together with y. |
| `y` | `number` |  | Y in window-local screenshot pixels. Must be provided together with x. |






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `element_token` | `string` |  | Element handle `<snapshot_id>:<row>` from get_window_state: row `[11]` of snapshot s0000002a is "s0000002a:11". |
| `pid` | `integer` |  | Target process ID. Optional with element_token (the token carries the pid). |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |
| `ui_tree_revision` | `integer` |  | The `ui_tree_revision` of the get_window_state read this action was planned from. The action is refused with `stale_revision`, before any input is delivered, when a later read of the same window saw the tree change or the driver has no revision for the window. It covers changes a read has observed: the driver does not watch the window between reads. Minimum: 0. |

## Typing tools

Type text into a field or window.

### `type_text`

Effect: destructive. Platforms: macOS, Linux, Windows.




**macOS**



Insert text via `AXSetAttribute(kAXSelectedText)` into the element given by `element_token`, or the pid's focused element. Does not press keys: use `press_key` / `hotkey` for Return, Escape, arrows. If AX insertion is unsupported (Chromium/Electron) or unsafe (LibreOffice), it falls back to CGEvent typing when the route fits the transport budget; longer routes are refused with a safe chunk size.

Web content (browser tabs, Slack, VS Code): AXValue is not proof the DOM saw the text, so the result is `effect:"unverifiable"` and Electron web content refuses background delivery. For a browser tab use the `page` tool. For an embedded web view pass `x, y` (no element_token) to pixel-click the field then type in one call; a pixel click will not reliably open a closed control, so AX-press it open first. Confirm from the screenshot, and use `delivery_mode:"foreground"` only if background still drops the text.
When key events are needed, an `element_token` target whose keyboard focus cannot be confirmed is refused with `target_focus_unconfirmed`, effect "refused", and no key sent. Several known actions: one `run_steps` (`get_guide({topic:"batching"})`).

**macOS parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `delay_ms` | `integer` |  | Ms between characters in the CGEvent fallback. Default 0: characters go in batched key events, fast. Set a positive value for one paced key per character (debounced search boxes). Range: 0 to 200. |
| `delivery_mode` | `"background" \| "foreground"` |  | Default "background": AX insert, then CGEvent keys, no focus steal. "foreground": front the window, type, restore; last resort for surfaces (WhatsApp/Catalyst) where background keys do not land. |
| `element_token` | `string` |  | Element handle `<snapshot_id>:<row>` from get_window_state: row `[11]` of snapshot s0000002a is "s0000002a:11". |
| `locked_input` | `boolean` |  | Send the keys even while the screen is locked, when window_id is its app's only on-screen window and neither an element nor x,y is addressed. The lock hides the window from accessibility, so the keys go unverified. Default false: a locked screen refuses. |
| `pid` | `integer` |  | Target process ID. |
| `post_action_wait` | `"default" \| "none"` |  | "none" returns without waiting up to 300 ms for a new window, menu, dialog or foreground change; a change seen later is reported on the next action's result. |
| `scope` | `"window" \| "desktop"` | `"window"` | "desktop" with no pid/window_id types into the frontmost app. |
| `text` | `string` | required | Text to insert. |
| `window_id` | `integer` |  | Window ID. Omit with element_token. |
| `x` | `number` |  | Screenshot-pixel X of the field (get_window_state PNG, as in click). With y and no element_token, pixel-clicks to focus, then types. |
| `y` | `number` |  | Screenshot-pixel Y (see x). |






**Linux**



Type text to a window via XSendEvent (KeyPress/KeyRelease). No focus steal. Several known actions: one `run_steps` (`get_guide({topic:"batching"})`).

**Linux parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `coordinate_frame` | `"window" \| "desktop"` |  | Frame of x/y (and from_x/from_y/to_x/to_y). Default "window": window-local screenshot pixels as returned by get_window_state. "desktop": full-screen pixels as returned by get_desktop_state, translated to the target window. Passing scope:"desktop" together with pid/window_id means the same thing. |
| `delay_ms` | `integer` |  | Milliseconds between characters. Default 0 sends batched key events (up to 16 per batch; Return and Tab stay real key presses). A positive value sends one key per character with this pause, for debounced search boxes and autocomplete. Range: 0 to 200. |
| `delivery_mode` | `"background" \| "foreground"` | `"background"` | Input delivery mode. 'background' (default) never activates or raises the target window. On X11 it injects via XTEST / the XInput2 master pointer (no focus steal). On Wayland it goes through libei + xdg-desktop-portal, which injects to the compositor's input focus: Wayland's security model has no per-window background targeting, so a specific non-focused window cannot be aimed at; when no libei backend is available the tool returns a structured background_unavailable error. 'foreground' is the explicit escalation: activate the target (X11 _NET_ACTIVE_WINDOW; Wayland compositor activate), inject, then restore the prior active window; a brief focus swap unless the target was already active. Matches the macOS / Windows delivery_mode surface. |
| `element_token` | `string` |  | Element handle `<snapshot_id>:<row>` from get_window_state: row `[11]` of snapshot s0000002a is "s0000002a:11". |
| `pid` | `integer` |  | Target process ID. Omit with scope "desktop" to type into the focused application. |
| `scope` | `"window" \| "desktop"` | `"window"` | Use "desktop" with no pid to type into the focused application. Default "window". |
| `text` | `string` | required | Text to type. |
| `window_id` | `integer` |  | Window id from list_windows. Required with x/y; optional with element_token (the token carries it). |
| `x` | `number` |  | Pixel X of the field to type into: the element px action form. Pass x,y (no element_token) and the tool pixel-clicks there to establish real renderer focus, then types. Use for Chromium/Electron inputs the AX path can't reach. Window-local pixels of the target window's own get_window_state screenshot by default (same convention as click); for get_desktop_state pixels pass scope:"desktop" (or coordinate_frame:"desktop"): a bare pid+x/y is otherwise misinterpreted as window-local and can focus the wrong widget. |
| `y` | `number` |  | Pixel Y of the field (see x). |






**Windows**



Insert text into the target pid via character-by-character PostMessage(WM_CHAR) to the focused window. No focus steal.

Special keys (Return, Escape, arrows, Tab) go through `press_key` / `hotkey`: they are not text.

**Routing on Windows.** `element_token` selects a specific UIA element and writes its ValuePattern value. For no-element foreground typing, a separate capability-gated path can use the exact focused UIA Document only when it is writable and empty. Eligibility depends on control capabilities and live focus, not app names. Chromium/Electron windows keep their existing boundary because a UIA value echo does not prove that the renderer accepted the text. The path reads the value and caret back; after SetValue starts, an unverifiable result requires a fresh observation before any retry and is never replayed through native input. This replaces the full ValuePattern value, so rich-text formatting and native undo behavior are not guaranteed; single-line Edit controls keep the existing input route. For other XAML / WinUI3 / UWP cases, use `element_token` from `get_window_state`; background WM_CHAR does not reach their CoreInput dispatcher. Native ConsoleHost on Windows ARM64 is hard-refused because it can accept synthesized Unicode events without delivering them; use a process or PTY setup channel instead. Legacy Win32 apps still use the PostMessage path, preserving the no-focus-steal property.

`delay_ms` (0–200, default 0) sets the pace on the PostMessage and SendInput paths. 0 sends text in batches of up to 16 UTF-16 units; Return and Tab stay real key presses. A positive value sends one key per character with that pause, for debounced search boxes and autocomplete. If a target takes only part of a batch, the rest is retyped one paced key at a time. Ignored on the UIA path (SetValue is atomic). Several known actions: one `run_steps` (`get_guide({topic:"batching"})`).

**Windows parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `delay_ms` | `integer` |  | Milliseconds between characters. Default 0 sends batched key events; a positive value sends one key per character with this pause. Range: 0 to 200. |
| `delivery_mode` | `"background" \| "foreground"` |  | Input delivery mode. 'background' (default) never swaps foreground: it routes through UIA Invoke / PostMessage and the window is never raised. For targets whose input stack silently drops posted events (Chromium/Electron content, GTK buttons, VCL/LibreOffice accelerators) the tool returns a structured background_unavailable error rather than fronting. 'foreground' is the explicit escalation: a brief SetForegroundWindow swap + SendInput, restoring the prior foreground afterward. IMPORTANT: 'background' is not a hint to weigh; it is the mandatory first attempt. Do NOT pass 'foreground' preemptively because a target 'looks like' GTK/Chromium/Electron; the DRIVER decides when background is impossible and tells you so via a background_unavailable error (or a verified no-op). Only THEN re-issue the same action with 'foreground'. The lists above are the driver's detectors, not a checklist for you to front on a guess: fronting up-front needlessly steals the user's focus and is a bug, not a shortcut. Matches the macOS delivery_mode surface. |
| `element_token` | `string` |  | Opaque element handle from get_window_state. When supplied, type_text writes through UIA ValuePattern and reads that exact element back by handle. The shared ActionResult is confirmed only when the complete expected value is synchronously visible. If SetValue succeeds but read-back is stale or unavailable, the result is unverifiable with no escalation; take a fresh snapshot before retrying because deferred providers may publish only after this call returns. |
| `pid` | `integer` |  | Target process ID. |
| `scope` | `"window" \| "desktop"` |  | Use desktop with no pid/window_id to type into the current foreground application. |
| `text` | `string` | required | Text to insert at the focused element's cursor. |
| `window_id` | `integer` |  | HWND of the target window. Omit when element_token is supplied (the token carries it). |
| `x` | `number` |  | Window-local screenshot-pixel X of the field to type into: the element px action form. Pass x,y (no element_token) and the tool pixel-clicks there to establish real renderer focus, then types. Use for Chromium/Electron inputs the UIA/WM_CHAR path can't reach. Read straight off the get_window_state PNG, same convention as click. |
| `y` | `number` |  | Window-local screenshot-pixel Y of the field (see x). |






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `literal` | `boolean` |  | Type text exactly as given; by default a trailing run of unbalanced agent-protocol closing tags is dropped. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |
| `target` | `object` |  | Preferred per-call target: an exact window (`kind="window"`, `pid`, `window_id`) or the primary desktop (`kind="desktop"`, `display_id="primary"`). |
| `target.display_id` | `string` |  |  |
| `target.kind` | `"window" \| "desktop"` |  |  |
| `target.pid` | `integer` |  | Minimum: 0. |
| `target.window_id` | `integer` |  | Minimum: 0. |
| `ui_tree_revision` | `integer` |  | The `ui_tree_revision` of the get_window_state read this action was planned from. The action is refused with `stale_revision`, before any input is delivered, when a later read of the same window saw the tree change or the driver has no revision for the window. It covers changes a read has observed: the driver does not watch the window between reads. Minimum: 0. |

**Example arguments**

```json
{"text":"<text>"}
```

## Key and shortcut tools

Press keys and keyboard shortcuts.

### `press_key`

Effect: destructive. Platforms: macOS, Linux, Windows.




**macOS**



Press and release one key. `delivery_mode` as in click/type_text.
- `background` (default): posts to the pid without raising the window; with `element_token` it focuses that element first.
- `foreground`: fronts the exact window (needs `window_id`), sends a real HID key transition (Chromium content, inline editors, menu equivalents), then restores the prior app.

An element target whose focus cannot be confirmed is refused with `target_focus_unconfirmed`, effect "refused", and no key dispatched.
Confirmed only when a native AX value/selection read-back changes; otherwise `effect:"unverifiable"` (not a delivery failure). Keys: return, tab, escape, up/down/left/right, space, delete, home, end, pageup, pagedown, f1-f12, any letter or digit. Several known actions: one `run_steps` (`get_guide({topic:"batching"})`).

**macOS parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `delivery_mode` | `"background" \| "foreground"` |  | Default "background": no fronting or focus steal. "foreground": briefly front the window, act, restore the prior app; last resort when background did not land. |
| `key` | `string` | required | Key name. |
| `locked_input` | `boolean` |  | Send the keys even while the screen is locked, when window_id is its app's only on-screen window and neither an element nor x,y is addressed. The lock hides the window from accessibility, so the keys go unverified. Default false: a locked screen refuses. |
| `modifiers` | `string[]` |  | cmd, shift, option/alt, ctrl, fn. |
| `pid` | `integer` |  | Target process ID. |
| `post_action_wait` | `"default" \| "none"` |  | "none" returns without waiting up to 300 ms for a new window, menu, dialog or foreground change; a change seen later is reported on the next action's result. |
| `scope` | `"window" \| "desktop"` | `"window"` | "desktop" with no pid/window_id sends to the frontmost app. |
| `window_id` | `integer` |  | Target window; required for foreground. Does not raise by itself. |
| `x` | `number` |  | Screenshot-pixel X: pixel-click to focus, then send the key. With y, no element_token. |
| `y` | `number` |  | Screenshot-pixel Y (see x). |






**Linux**



Press a key via XSendEvent to a window. No focus steal. Several known actions: one `run_steps` (`get_guide({topic:"batching"})`).

**Linux parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `coordinate_frame` | `"window" \| "desktop"` |  | Frame of x/y (and from_x/from_y/to_x/to_y). Default "window": window-local screenshot pixels as returned by get_window_state. "desktop": full-screen pixels as returned by get_desktop_state, translated to the target window. Passing scope:"desktop" together with pid/window_id means the same thing. |
| `delivery_mode` | `"background" \| "foreground"` | `"background"` | Input delivery mode. 'background' (default) never activates or raises the target window. On X11 it injects via XTEST / the XInput2 master pointer (no focus steal). On Wayland it goes through libei + xdg-desktop-portal, which injects to the compositor's input focus: Wayland's security model has no per-window background targeting, so a specific non-focused window cannot be aimed at; when no libei backend is available the tool returns a structured background_unavailable error. 'foreground' is the explicit escalation: activate the target (X11 _NET_ACTIVE_WINDOW; Wayland compositor activate), inject, then restore the prior active window; a brief focus swap unless the target was already active. Matches the macOS / Windows delivery_mode surface. |
| `key` | `string` | required | Key name: enter/return, tab, escape, space, backspace, delete, insert, home, end, pageup, pagedown, up, down, left, right, f1-f12, or any single ASCII character. |
| `modifiers` | `string[]` |  | Modifier keys held while the key is pressed: ctrl, shift, alt, super. |
| `pid` | `integer` |  | Target process ID. Omit with scope "desktop" to send the key to the focused application. |
| `scope` | `"window" \| "desktop"` | `"window"` | Use "desktop" with no pid to send the key to the focused application. Default "window". |
| `window_id` | `integer` |  | Window id from list_windows. Required with x/y or element_index; optional with element_token (the token carries it). |
| `x` | `number` |  | Pixel X: the element px action form: pixel-click there to focus, then send the key. Use when the key must go to a Chromium/Electron surface the AX path can't focus. Pass with y, no element_token. Window-local pixels by default (same convention as click); for get_desktop_state pixels pass scope:"desktop" (or coordinate_frame:"desktop"). |
| `y` | `number` |  | Pixel Y (see x). |






**Windows**



Press and release a single key. Background delivery uses PostMessage(WM_KEYDOWN/WM_KEYUP) without fronting the target; explicit foreground delivery uses SendInput.

Optional `window_id` selects a specific HWND when the pid owns more than one; without it the first visible top-level window for the pid is used.

Key vocabulary: return, tab, escape, up/down/left/right, space, delete, home, end, pageup, pagedown, f1-f12, plus any letter or digit. Optional `modifiers` array takes ctrl/shift/alt/win. For true combinations (ctrl+c), `hotkey` is a cleaner surface.

`element_token` addresses the cached UIA control. Foreground delivery focuses it before sending the key. Background native-control delivery posts to its exact HWND without focus preparation, or returns background_unavailable when no safe exact target exists. Embedded WebView elements retain their background focus-click route; do not rely on a native background key establishing focus for later keys without an element_token. Several known actions: one `run_steps` (`get_guide({topic:"batching"})`).

**Windows parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `delivery_mode` | `"background" \| "foreground"` |  | Input delivery mode. 'background' (default) never swaps foreground: it routes through UIA Invoke / PostMessage and the window is never raised. For targets whose input stack silently drops posted events (Chromium/Electron content, GTK buttons, VCL/LibreOffice accelerators) the tool returns a structured background_unavailable error rather than fronting. 'foreground' is the explicit escalation: a brief SetForegroundWindow swap + SendInput, restoring the prior foreground afterward. IMPORTANT: 'background' is not a hint to weigh; it is the mandatory first attempt. Do NOT pass 'foreground' preemptively because a target 'looks like' GTK/Chromium/Electron; the DRIVER decides when background is impossible and tells you so via a background_unavailable error (or a verified no-op). Only THEN re-issue the same action with 'foreground'. The lists above are the driver's detectors, not a checklist for you to front on a guess: fronting up-front needlessly steals the user's focus and is a bug, not a shortcut. Matches the macOS delivery_mode surface. |
| `key` | `string` | required | Key name (return, tab, escape, up, down, left, right, space, delete, home, end, pageup, pagedown, f1-f12, letter, digit). |
| `modifiers` | `string[]` |  | Optional modifier names held while the key is pressed (ctrl/shift/alt/win). |
| `pid` | `integer` |  | Target process ID. |
| `scope` | `"window" \| "desktop"` |  | Use desktop with no pid/window_id to send the key to the current foreground application. |
| `window_id` | `integer` |  | HWND for the target window. Omit when element_token is supplied; otherwise auto-resolves the pid's first visible window. |
| `x` | `number` |  | Window-local screenshot-pixel X: the element px action form: pixel-click there to focus, then send the key. Use when the key must go to a Chromium/Electron surface the UIA path can't focus. Pass with y, no element_token. |
| `y` | `number` |  | Window-local screenshot-pixel Y (see x). |






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `element_token` | `string` |  | Element handle `<snapshot_id>:<row>` from get_window_state: row `[11]` of snapshot s0000002a is "s0000002a:11". |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |
| `target` | `object` |  | Preferred per-call target: an exact window (`kind="window"`, `pid`, `window_id`) or the primary desktop (`kind="desktop"`, `display_id="primary"`). |
| `target.display_id` | `string` |  |  |
| `target.kind` | `"window" \| "desktop"` |  |  |
| `target.pid` | `integer` |  | Minimum: 0. |
| `target.window_id` | `integer` |  | Minimum: 0. |
| `ui_tree_revision` | `integer` |  | The `ui_tree_revision` of the get_window_state read this action was planned from. The action is refused with `stale_revision`, before any input is delivered, when a later read of the same window saw the tree change or the driver has no revision for the window. It covers changes a read has observed: the driver does not watch the window between reads. Minimum: 0. |

**Example arguments**

```json
{"key":"<key>"}
```

### `hotkey`

Effect: destructive. Platforms: macOS, Linux, Windows.




**macOS**



Press a key combination: e.g. `["cmd", "c"]` for Copy, `["cmd", "shift", "4"]` for screenshot selection. Follows the same `delivery_mode` ladder as click/type_text: it does NOT raise the window by default:
• `background` (default): post the combo to the target pid WITHOUT fronting or raising it; uses the macOS 14+ auth-message envelope. Chromium/Electron renderers often drop it anyway; an unverifiable result for one carries `escalation.recommended: "foreground"`. With an AX target, focus that exact element first. No top-level focus steal. `window_id` here only targets the combo; it does not raise. Background key events never reach a native app's menus, so when the combo is a menu item's key equivalent (cmd+s, cmd+w, ...) and the app is not in front, that menu item runs through accessibility instead (a disabled Save is saved through the app's scripting interface using Apple Events and verified on disk; this requires per-app Automation consent and may show macOS’s first-use consent prompt; denied permission refuses the save); a menu item macOS keeps disabled in the background is refused with `background_unavailable`. With serve --no-automation-prompts, scripting without granted consent refuses with `automation_consent_required`, without keyboard fallback.
• `foreground`: briefly front the window (NSMenu path, &lt; 1 ms via SLPSSetFrontProcessWithOptions) so native menu key-equivalents (Cmd+Z, Cmd+W) dispatch, then restore the prior frontmost; the explicit escalation for menu-bar shortcuts on non-Chromium apps that ignore a background combo. With an AX target or x,y, the focused field receives the chord through the foreground HID queue (needed by native Chromium fields such as the omnibox). Requires window_id.

A combo is never driver-verifiable (no read-back) → effect:"unverifiable"; confirm via screenshot. NOTE: a keyboard combo does NOT focus a text field; to type into a backgrounded Electron input, establish real renderer focus with a PIXEL click first, then `type_text`. If an app only accepts paste, call `clipboard_write`, then `clipboard_read` and verify its types (and text when applicable) before selecting or replacing editor content; only then send Cmd+V.

Recognized modifiers: cmd/command, shift, option/alt, ctrl/control, fn. Non-modifier keys use the same vocabulary as `press_key`. Order: modifiers first, one non-modifier last.

**macOS parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `delivery_mode` | `"background" \| "foreground"` |  | Default "background": no fronting or focus steal. "foreground": briefly front the target, act, then restore the prior app; the last resort when background did not land. |
| `keys` | `string[]` | required | Modifier(s) and one non-modifier key, e.g. ["cmd", "c"]. Items: 2 to any. |
| `pid` | `integer` |  | Target process ID. Required with x, y; optional with element_token (the token carries the pid). |
| `post_action_wait` | `"default" \| "none"` |  | "none" returns without waiting up to 300 ms for a new window, menu, dialog or foreground change; a change seen later is reported on the next action's result. |
| `scope` | `"window" \| "desktop"` | `"window"` | Use desktop with no pid/window_id to send the chord to the frontmost application. |
| `window_id` | `integer` |  | Target window. Required for delivery_mode:"foreground" (the NSMenu activation needs a window). Does NOT itself raise the window: raising is gated on delivery_mode. |
| `x` | `number` |  | Screenshot-pixel X: the element px action form: pixel-click there to focus, then send the combo (so e.g. Cmd+V pastes into that field). Pass with y. Use for Chromium/Electron surfaces the background combo can't reach. |
| `y` | `number` |  | Screenshot-pixel Y (see x). |






**Linux**



Press a combination of keys simultaneously, e.g. ["ctrl","c"] for Copy. Delivered to the target window without focus steal (real key events from a virtual master keyboard on X11); target does NOT need to be frontmost. Window-manager chords cannot reach the WM that way: alt+F4 on a window target closes that window through the WM (_NET_CLOSE_WINDOW, effect confirmed when it unmaps); super+*, alt+tab, ctrl+alt+* and other WM bindings are refused with code wm_chord_unavailable; use bring_to_front / list_windows / kill_app or delivery_mode:"foreground" instead.

**Linux parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `delivery_mode` | `"background" \| "foreground"` | `"background"` | Input delivery mode. 'background' (default) never activates or raises the target window. On X11 it injects via XTEST / the XInput2 master pointer (no focus steal). On Wayland it goes through libei + xdg-desktop-portal, which injects to the compositor's input focus: Wayland's security model has no per-window background targeting, so a specific non-focused window cannot be aimed at; when no libei backend is available the tool returns a structured background_unavailable error. 'foreground' is the explicit escalation: activate the target (X11 _NET_ACTIVE_WINDOW; Wayland compositor activate), inject, then restore the prior active window; a brief focus swap unless the target was already active. Matches the macOS / Windows delivery_mode surface. |
| `keys` | `string[]` | required | Modifier(s) + one non-modifier key, e.g. ["ctrl","c"]. Items: 2 to any. |
| `pid` | `integer` |  | Target process ID. Omit with scope "desktop" to send the chord to the focused application. |
| `scope` | `"window" \| "desktop"` | `"window"` | Use "desktop" with no pid to send the chord to the focused application. Default "window". |
| `window_id` | `integer` |  | Window id from list_windows. Required with x/y or element_index; optional with element_token (the token carries it). |
| `x` | `number` |  | Screenshot-pixel X: the element px action form: pixel-click there to focus, then send the combo (so e.g. Ctrl+V pastes into that field). Pass with y. Use for Chromium/Electron surfaces the background combo can't reach. |
| `y` | `number` |  | Screenshot-pixel Y (see x). |






**Windows**



Press a combination of keys simultaneously: e.g. `["ctrl", "c"]` for Copy, `["ctrl", "shift", "t"]` for reopen-closed-tab. Dispatch is target-aware:

- **Modern XAML / WinUI / UWP targets** in background delivery route through UI Automation: the driver walks the target's accessibility subtree, finds a descendant whose AcceleratorKey (or `(Ctrl+X)`-style name hint) matches the combo, and invokes it. No focus steal, no system-queue input. When no element advertises the combo (e.g. Save behind a closed File menu), the call returns a structured `background_unavailable` refusal; retry with `delivery_mode:"foreground"` to send the chord through `SendInput`.

- **Legacy Win32 targets with modifiers** (Ctrl+S, Alt+Tab, etc.) route through `SendInput` against the system input queue, with a brief `SetForegroundWindow` swap so the events land on the target. This path is necessary because PostMessage(WM_KEYDOWN, VK_CONTROL) does NOT update the OS-wide modifier state visible to `GetKeyState` / `TranslateAccelerator`, so Win32 apps that bind accelerators via `TranslateAccelerator` (LibreOffice, FAR, classic Notepad, etc.) never see the combo as a real accelerator on the PostMessage-only path. Trade-off: brief foreground swap (mitigated by restoring the previous foreground after the keystrokes flush). Requires the daemon to have UIAccess integrity so `SetForegroundWindow` is permitted: the MCP proxy auto-prefers the `cua-driver-uia.exe` worker pipe when both daemons are running.

- **Legacy Win32 targets without modifiers** (plain `enter`, `tab`, `f5`, etc.) route through `PostMessage(WM_KEYDOWN/UP)`: no focus steal, no need to update modifier state.

The target does NOT need to be frontmost in any branch.

**`window_id`** (optional): explicit HWND when the pid owns more than one window; otherwise the pid's first visible window is used.

Recognized modifiers: ctrl/control, shift, alt, win/windows. Non-modifier keys use the same vocabulary as `press_key` (return, tab, escape, up/down/left/right, space, delete, home, end, pageup, pagedown, f1-f12, letters, digits). Order: modifiers first, one non-modifier last.

**Windows parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `delivery_mode` | `"background" \| "foreground"` |  | Input delivery mode. 'background' (default) never swaps foreground: it routes through UIA Invoke / PostMessage and the window is never raised. For targets whose input stack silently drops posted events (Chromium/Electron content, GTK buttons, VCL/LibreOffice accelerators) the tool returns a structured background_unavailable error rather than fronting. 'foreground' is the explicit escalation: a brief SetForegroundWindow swap + SendInput, restoring the prior foreground afterward. IMPORTANT: 'background' is not a hint to weigh; it is the mandatory first attempt. Do NOT pass 'foreground' preemptively because a target 'looks like' GTK/Chromium/Electron; the DRIVER decides when background is impossible and tells you so via a background_unavailable error (or a verified no-op). Only THEN re-issue the same action with 'foreground'. The lists above are the driver's detectors, not a checklist for you to front on a guess: fronting up-front needlessly steals the user's focus and is a bug, not a shortcut. Matches the macOS delivery_mode surface. |
| `keys` | `string[]` | required | Modifier(s) and one non-modifier key, e.g. ["ctrl", "c"]. Items: 2 to any. |
| `pid` | `integer` |  | Target process ID. |
| `scope` | `"window" \| "desktop"` |  | Use desktop with no pid/window_id to send the hotkey to the current foreground application. |
| `window_id` | `integer` |  | Explicit HWND when the pid owns multiple windows. |
| `x` | `number` |  | Window-local screenshot-pixel X: the element px action form: pixel-click there to focus, then send the combo (so e.g. Ctrl+V pastes into that field). Pass with y. Use for Chromium/Electron surfaces the background combo can't reach. |
| `y` | `number` |  | Window-local screenshot-pixel Y (see x). |






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `element_token` | `string` |  | Element handle `<snapshot_id>:<row>` from get_window_state: row `[11]` of snapshot s0000002a is "s0000002a:11". |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |
| `target` | `object` |  | Preferred per-call target: an exact window (`kind="window"`, `pid`, `window_id`) or the primary desktop (`kind="desktop"`, `display_id="primary"`). |
| `target.display_id` | `string` |  |  |
| `target.kind` | `"window" \| "desktop"` |  |  |
| `target.pid` | `integer` |  | Minimum: 0. |
| `target.window_id` | `integer` |  | Minimum: 0. |
| `ui_tree_revision` | `integer` |  | The `ui_tree_revision` of the get_window_state read this action was planned from. The action is refused with `stale_revision`, before any input is delivered, when a later read of the same window saw the tree change or the driver has no revision for the window. It covers changes a read has observed: the driver does not watch the window between reads. Minimum: 0. |

**Example arguments**

```json
{"keys":["<key>","<key>"]}
```

## Value and clipboard tools

Set element values and read or write the clipboard.

### `set_value`

Effect: destructive, idempotent. Platforms: macOS, Linux, Windows.




**macOS**



Set an element's value by `element_token`. A popup button / select dropdown: selects the menu item whose title or value matches `value` (case-insensitive). Safari `<select>` is set through the DOM; AppKit and Chromium popups list items only while open, so the menu is opened, the item pressed and the menu closed again (in the background the user's front window keeps key focus). An unknown value lists the options. A native app's own non-secure single-line text fields: select the whole value, type its replacement and end editing. Other elements: write AXValue (sliders, steppers, date pickers, search and secure fields, and any browser or web field, sent no keys). `committed` distinguishes an ended typed edit with the value in place from `not_committed` or an AX-only `unproven` readback. Committed does not mean saved to disk.

A LibreOffice Calc cell ignores AXValue writes, so set_value on a cell goes to it through the Name Box with keys posted to its window (Cmd+Shift+F5, the address, Return), types the value and Return (an empty value clears the cell), and reads the cell back into cell_value; the app stays in the background. On the Name Box itself the value is a cell address to go to. A value with Tab or Return is refused: one cell takes one entry.

A Finder file name cell (list or icon view, not being edited) is renamed through Finder's scripting interface with Finder left in the background, and the new name is read back from disk; the value is the full new name with its extension. macOS may prompt for Automation consent; with serve --no-automation-prompts, ungranted consent refuses with automation_consent_required. Finder's Get Info `Name` field is refused with `file_name_needs_rename`. For free-form text in web inputs use `type_text_chars`: WebKit ignores AXValue writes.

**macOS parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `post_action_wait` | `"default" \| "none"` |  | "none" returns without waiting up to 300 ms for a new window, menu, dialog or foreground change; a change seen later is reported on the next action's result. |
| `value` | `string` | required | New value, coerced to the element's type. |
| `window_id` | `integer` |  | Window ID. Omit with element_token. |






**Linux**



Set value of an AT-SPI element via SetValue action.

**Linux parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `delivery_mode` | `"background" \| "foreground"` | `"background"` | Input delivery mode. 'background' (default) never activates or raises the target window. On X11 it injects via XTEST / the XInput2 master pointer (no focus steal). On Wayland it goes through libei + xdg-desktop-portal, which injects to the compositor's input focus: Wayland's security model has no per-window background targeting, so a specific non-focused window cannot be aimed at; when no libei backend is available the tool returns a structured background_unavailable error. 'foreground' is the explicit escalation: activate the target (X11 _NET_ACTIVE_WINDOW; Wayland compositor activate), inject, then restore the prior active window; a brief focus swap unless the target was already active. Matches the macOS / Windows delivery_mode surface. |
| `value` | `string` | required | New value. Written through AT-SPI EditableText/Value when the element exposes them; otherwise (GTK2 spin scales, VCL spin buttons) the field is clicked with the session's real pointer, its text selected and replaced through the virtual keyboard and committed with Tab, then read back. |
| `window_id` | `integer` |  | Omit when element_token is supplied (the token carries it). |






**Windows**



Set a value on a UIA element via the ValuePattern interface.

Two semantic modes (matching Swift's split):
- **Standard input** (text fields, sliders, combo box edit): writes the value directly through UIA `IUIAutomationValuePattern::SetValue`. This is the canonical Windows write path, equivalent to Swift's `AXValue` write.
- **ComboBox**: on a native Win32 combo box (WinForms, MFC, dialogs) selects the option whose text matches `value` and sends the app the notifications a user's choice sends (CBN_SELENDOK, CBN_SELCHANGE), without focusing the window; an editable combo gets the text typed into its edit field. A drop-down list without that option is refused with the list of options. Other combo boxes get a UIA value write, which the app may not treat as a selection.

For free-form text entry that the target accepts via keystrokes only, prefer `type_text`: UIA ValuePattern writes are ignored by some web inputs (same caveat as Swift's `AXValue`-vs-WebKit).

**Windows parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `delivery_mode` | `"background" \| "foreground"` |  | Input delivery mode. 'background' (default) never swaps foreground: it routes through UIA Invoke / PostMessage and the window is never raised. For targets whose input stack silently drops posted events (Chromium/Electron content, GTK buttons, VCL/LibreOffice accelerators) the tool returns a structured background_unavailable error rather than fronting. 'foreground' is the explicit escalation: a brief SetForegroundWindow swap + SendInput, restoring the prior foreground afterward. IMPORTANT: 'background' is not a hint to weigh; it is the mandatory first attempt. Do NOT pass 'foreground' preemptively because a target 'looks like' GTK/Chromium/Electron; the DRIVER decides when background is impossible and tells you so via a background_unavailable error (or a verified no-op). Only THEN re-issue the same action with 'foreground'. The lists above are the driver's detectors, not a checklist for you to front on a guess: fronting up-front needlessly steals the user's focus and is a bug, not a shortcut. Matches the macOS delivery_mode surface. |
| `value` | `string` | required | New value. UIA will coerce to the element's native type. |
| `window_id` | `integer` |  | HWND of the window. Omit when element_token is supplied (the token carries it). |






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `element_token` | `string` |  | Element handle `<snapshot_id>:<row>` from get_window_state: row `[11]` of snapshot s0000002a is "s0000002a:11". |
| `pid` | `integer` |  | Target process ID. Optional with element_token (the token carries the pid). |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |
| `ui_tree_revision` | `integer` |  | The `ui_tree_revision` of the get_window_state read this action was planned from. The action is refused with `stale_revision`, before any input is delivered, when a later read of the same window saw the tree change or the driver has no revision for the window. It covers changes a read has observed: the driver does not watch the window between reads. Minimum: 0. |

**Example arguments**

```json
{"value":"<value>"}
```

### `clipboard_read`

List available system clipboard types and optionally return privacy-sensitive plain text. Clipboard content is never retained in telemetry.

Effect: read-only. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `include_text` | `boolean` | `false` | Return plain-text clipboard content in addition to the available types. Clipboard content is privacy-sensitive and is never retained in telemetry. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |

### `clipboard_write`

Replace the system clipboard with exactly one value: plain text, an image from an absolute local path, or a file URL from an absolute local path. Returns the available types for read-back before paste.

Effect: destructive, idempotent. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `file_path` | `string` |  | Absolute path to a local file to place on the clipboard as a file URL. |
| `image_path` | `string` |  | Absolute path to a local image to place on the clipboard. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |
| `text` | `string` |  | Plain text to place on the clipboard. |


---

<!-- page 6 -->

**Страница 6. MCP tools — pointer, cursor and browser** — <https://cua.ai/docs/cua-driver/reference/mcp-tools/pointer-cursor-and-browser>

# Pointer, cursor and browser

Drag, scroll and move the pointer; the agent cursor; web pages and browser input.

> Agent discovery: use [the Cua documentation index](https://cua.ai/docs/llms.txt) to find related pages and their Markdown URLs.







| Tool | Description | Platforms |
| --- | --- | --- |
| [`drag`](#drag) | Press-drag-release gesture from (from_x, from_y) to (to_x, to_y) in window-local screenshot pixels: the same space get_window_state returns. | macOS, Linux, Windows |
| [`scroll`](#scroll) | Scroll the target pid. | macOS, Linux, Windows |
| [`move_cursor`](#move_cursor) | Move a cursor to (x, y). | macOS, Linux, Windows |
| [`mouse_button_down`](#mouse_button_down) | Press and hold a mouse button at (x,y) via background X11 delivery. | Linux |
| [`mouse_button_up`](#mouse_button_up) | Release a previously-held mouse button via background X11 delivery. | Linux |
| [`mouse_drag`](#mouse_drag) | Move a previously-held mouse button to a new point via background X11 delivery. | Linux |
| [`parallel_mouse_drag`](#parallel_mouse_drag) | Run multiple mouse drag gestures concurrently via Linux MPX/XI2 virtual master pointers. | Linux |
| [`set_agent_cursor_enabled`](#set_agent_cursor_enabled) | Show or hide the agent cursor owned by a session. | macOS, Linux, Windows |
| [`set_agent_cursor_motion`](#set_agent_cursor_motion) | Configure the movement style, timing, effects and visibility timing for a session cursor. | macOS, Linux, Windows |
| [`set_agent_cursor_theme`](#set_agent_cursor_theme) | Select an already-installed cursor theme for a session. | macOS, Linux, Windows |
| [`set_agent_cursor_badge`](#set_agent_cursor_badge) | Show or hide the session label text beneath a session's cursor. | macOS, Linux, Windows |
| [`get_agent_cursor_state`](#get_agent_cursor_state) | Return the session cursor's theme, semantic playback, position, visibility, motion, and badge settings. | macOS, Linux, Windows |
| [`page`](#page) | Read-only legacy browser compatibility tool: read a page's text or query its DOM. | macOS, Linux, Windows |
| [`get_browser_state`](#get_browser_state) | Read-only browser inspection. | macOS, Linux, Windows |
| [`browser_prepare`](#browser_prepare) | Attach the browser tools to a browser. | macOS, Linux, Windows |
| [`browser_navigate`](#browser_navigate) | Navigate one tab of an exactly-bound browser target to a new URL (http/https/about only). | macOS, Linux, Windows |
| [`browser_motion_policy`](#browser_motion_policy) | Apply or clear the standard prefers-reduced-motion media emulation for one exactly-bound driver-owned browser tab. | macOS, Linux, Windows |
| [`browser_click`](#browser_click) | Click a page element (by ref) or viewport coordinates in an exactly-bound tab. | macOS, Linux, Windows |
| [`browser_type`](#browser_type) | Type text into an exactly-bound tab via the Input domain. | macOS, Linux, Windows |
| [`browser_select`](#browser_select) | Select one option of a native HTML &lt;select&gt; ref on an exactly-bound tab without opening its popup. | macOS, Linux, Windows |
| [`browser_pointer`](#browser_pointer) | Perform hover, right-click, double-click, scroll, or drag in an exactly-bound browser tab. | macOS, Linux, Windows |
| [`browser_dialog`](#browser_dialog) | Inspect or resolve a page-owned JavaScript alert, confirm, prompt, or beforeunload dialog on one exactly-bound tab. | macOS, Linux, Windows |
| [`browser_set_input_files`](#browser_set_input_files) | Assign one or more explicit absolute local files to an exact live &lt;input type=file&gt; ref through CDP. | macOS, Linux, Windows |
| [`browser_download`](#browser_download) | Trigger one download through an exact live browser ref and save it inside an explicitly approved directory. | macOS, Linux, Windows |

Served by `cua-driver mcp`; see [MCP tools](</docs/cua-driver/reference/mcp-tools>) for every tool.

## Pointer tools

Drag, scroll, move the pointer, and press or release buttons.

### `drag`

Effect: destructive. Platforms: macOS, Linux, Windows.




**macOS**



Press-drag-release gesture from (from_x, from_y) to (to_x, to_y) in window-local screenshot pixels: the same space get_window_state returns. Top-left origin of the target's window.

Use for: marquee/lasso selection, drag-and-drop, resizing via a handle, scrubbing a slider, repositioning a panel.

`duration_ms` (default 500) is the wall-clock budget for the path between mouse-down and mouse-up; `steps` (default 20) is the number of intermediate mouseDragged events linearly interpolated along the path. Increase both for slower, more human drags; decrease for snap gestures.

`modifier` keys (cmd/shift/option/ctrl) are held across the entire gesture.

When `from_zoom` is true, coordinates are in the last zoom image for this pid; the driver maps them back to window coordinates before dispatching.

A window-scoped drag (pid + window_id) runs in the background by default: the gesture is posted to that window, the real pointer does not move, and the user's frontmost window keeps focus. It works for controls that follow the drag events: sliders, canvases, and pointer-event widgets on web pages in Chrome. In an Electron window the driver sends the gesture from the app's main process, so pointer-capture widgets and HTML5 drag and drop also drop there. Elsewhere, a drag that starts a macOS drag-and-drop session (reordering a list by drag and drop, moving a file) holds the drop point until the session ends there. If the session is still open after that, the drop did not land and the result is background_unavailable with reason drag_and_drop_session. For a page in a browser tab already bound with get_browser_state, browser_pointer action:"drag" drives the same gesture through CDP with page refs. The result is not driver-verified: confirm with a screenshot or the accessibility tree, and only if nothing changed retry with delivery_mode:"foreground", which briefly fronts the window and moves the physical pointer. Limits and fallbacks: `get_guide({topic:"drag"})`.

**macOS parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `button` | `"left" \| "right" \| "middle"` |  | Mouse button used for the drag. Default: left. |
| `delivery_mode` | `"background" \| "foreground"` |  | Window-scoped drag on macOS: "background" (default) posts the press, drag and release to the exact window (window_id required) without moving the pointer, raising the window or taking the user's focus. "foreground" briefly fronts the window, drives the physical pointer through the gesture, then restores the prior frontmost app; use it only when a background drag had no effect. Desktop scope ignores this field. |
| `duration_ms` | `integer` |  | Wall-clock duration of the drag path between mouseDown and mouseUp. Default: 500. Range: 0 to 10000. |
| `from_x` | `number` | required | Drag-start X in window-local screenshot pixels. Top-left origin. |
| `from_y` | `number` | required | Drag-start Y in window-local screenshot pixels. Top-left origin. |
| `from_zoom` | `boolean` |  | When true, coordinates are in the last zoom image for this pid; driver maps back to window coordinates. |
| `modifier` | `string[]` |  | Modifier keys held across the entire gesture: cmd/shift/option/ctrl. |
| `pid` | `integer` |  | Target process ID. |
| `post_action_wait` | `"default" \| "none"` |  | "none" returns without waiting up to 300 ms for a new window, menu, dialog or foreground change; a change seen later is reported on the next action's result. |
| `scope` | `"window" \| "desktop"` | `"window"` | Use desktop with no pid/window_id for native get_desktop_state screenshot coordinates. |
| `steps` | `integer` |  | Number of intermediate mouseDragged events linearly interpolated along the path. Default: 20. Range: 1 to 200. |
| `to_x` | `number` | required | Drag-end X in window-local screenshot pixels. |
| `to_y` | `number` | required | Drag-end Y in window-local screenshot pixels. |
| `window_id` | `integer` |  | CGWindowID for the window the pixel coordinates were measured against. Optional only when pid owns exactly one eligible top-level window; otherwise the action refuses with ambiguous_window_target. |






**Linux**



Press-drag-release gesture from (from_x, from_y) to (to_x, to_y) in window-local screenshot pixels. Background delivery on X11 is one real held gesture on the session's virtual master pointer (path mpx_pointer: press, interpolated motion, release); it lands on GTK/VCL/Qt/Chromium; a point covered by another application's window is refused (target_occluded), one covered by this app's own dialog is retargeted to it. Headless servers fall back to XSendEvent. duration_ms (default 500), steps (default 20). No focus steal. Limits and fallbacks: `get_guide({topic:"drag"})`.

**Linux parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `button` | `"left" \| "right" \| "middle"` |  | Mouse button. Default "left". |
| `coordinate_frame` | `"window" \| "desktop"` |  | Frame of x/y (and from_x/from_y/to_x/to_y). Default "window": window-local screenshot pixels as returned by get_window_state. "desktop": full-screen pixels as returned by get_desktop_state, translated to the target window. Passing scope:"desktop" together with pid/window_id means the same thing. |
| `cursor_id` | `string` |  | Optional multi-cursor instance id. Default: 'default'. |
| `delivery_mode` | `"background" \| "foreground"` | `"background"` | Input delivery mode. 'background' (default) never activates or raises the target window. On X11 it injects via XTEST / the XInput2 master pointer (no focus steal). On Wayland it goes through libei + xdg-desktop-portal, which injects to the compositor's input focus: Wayland's security model has no per-window background targeting, so a specific non-focused window cannot be aimed at; when no libei backend is available the tool returns a structured background_unavailable error. 'foreground' is the explicit escalation: activate the target (X11 _NET_ACTIVE_WINDOW; Wayland compositor activate), inject, then restore the prior active window; a brief focus swap unless the target was already active. Matches the macOS / Windows delivery_mode surface. |
| `duration_ms` | `integer` |  | Total drag duration. Default: 500. Range: 0 to 10000. |
| `from_x` | `number` | required | Drag start X: window-local pixels of the target window's own get_window_state screenshot; pass scope:"desktop" for get_desktop_state pixels. |
| `from_y` | `number` | required | Drag start Y (same frame as from_x). |
| `from_zoom` | `boolean` |  | Set true after a zoom call to auto-translate zoom-image pixel coordinates back to full-window space. |
| `modifier` | `string[]` |  | Modifier keys held during the action: cmd, shift, option/alt, ctrl. |
| `pid` | `integer` |  | Target process ID. Required unless scope is "desktop". |
| `scope` | `"window" \| "desktop"` | `"window"` | Use "desktop" with no pid/window_id for get_desktop_state screen coordinates. Default "window". |
| `steps` | `integer` |  | Intermediate MotionNotify events. Default: 20. Range: 1 to 200. |
| `to_x` | `number` | required | Drag end X (same frame as from_x). |
| `to_y` | `number` | required | Drag end Y (same frame as from_x). |
| `window_id` | `integer` |  | Target window XID. Required. |






**Windows**



Press-drag-release gesture from (from_x, from_y) to (to_x, to_y) in window-local screenshot pixels. duration_ms (default 500) is the wall-clock budget; steps (default 20) interpolates intermediate WM_MOUSEMOVE events along the path. Background delivery does not steal focus; delivery_mode:"foreground" activates the target and refuses with foreground_unavailable, sending nothing, when another window still covers the start point. After a zoom call, pass from_zoom=true. Drags that start on a window caption / title bar or resize border (i.e. moving or resizing the window itself) cannot be delivered in the background, the OS move/resize loop needs real pointer input, so they return background_unavailable; re-issue those with delivery_mode:"foreground". `modifier` holds keys from press to release in delivery_mode:"foreground" and scope:"desktop" via SendInput. Background drags with modifiers return background_unavailable because posted messages and pen injection cannot carry live modifier-key state. Limits and fallbacks: `get_guide({topic:"drag"})`.

**Windows parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `button` | `"left" \| "right" \| "middle"` |  | Mouse button. Default "left". |
| `delivery_mode` | `"background" \| "foreground"` |  | Input delivery mode. 'background' (default) never swaps foreground: it routes through UIA Invoke / PostMessage and the window is never raised. For targets whose input stack silently drops posted events (Chromium/Electron content, GTK buttons, VCL/LibreOffice accelerators) the tool returns a structured background_unavailable error rather than fronting. 'foreground' is the explicit escalation: a brief SetForegroundWindow swap + SendInput, restoring the prior foreground afterward. IMPORTANT: 'background' is not a hint to weigh; it is the mandatory first attempt. Do NOT pass 'foreground' preemptively because a target 'looks like' GTK/Chromium/Electron; the DRIVER decides when background is impossible and tells you so via a background_unavailable error (or a verified no-op). Only THEN re-issue the same action with 'foreground'. The lists above are the driver's detectors, not a checklist for you to front on a guess: fronting up-front needlessly steals the user's focus and is a bug, not a shortcut. Matches the macOS delivery_mode surface. |
| `duration_ms` | `integer` |  | Wall-clock duration of drag path. Default: 500. Range: 0 to 10000. |
| `from_x` | `number` | required | Drag-start X in window-local screenshot pixels. |
| `from_y` | `number` | required | Drag-start Y in window-local screenshot pixels. |
| `from_zoom` | `boolean` |  | When true, coordinates are in the last zoom image for this pid. |
| `modifier` | `string[]` |  | Modifier keys held during the action: cmd, shift, option/alt, ctrl. |
| `pid` | `integer` |  | Target process ID. |
| `scope` | `"window" \| "desktop"` |  | Use desktop with no pid/window_id for screen-absolute coordinates. |
| `steps` | `integer` |  | Number of intermediate WM_MOUSEMOVE events. Default: 20. Range: 1 to 200. |
| `to_x` | `number` | required | Drag-end X in window-local screenshot pixels. |
| `to_y` | `number` | required | Drag-end Y in window-local screenshot pixels. |
| `window_id` | `integer` |  | Target window handle (HWND). Optional: driver picks frontmost window of pid when omitted. |






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |
| `target` | `object` |  | Preferred per-call target: an exact window (`kind="window"`, `pid`, `window_id`) or the primary desktop (`kind="desktop"`, `display_id="primary"`). |
| `target.display_id` | `string` |  |  |
| `target.kind` | `"window" \| "desktop"` |  |  |
| `target.pid` | `integer` |  | Minimum: 0. |
| `target.window_id` | `integer` |  | Minimum: 0. |
| `ui_tree_revision` | `integer` |  | The `ui_tree_revision` of the get_window_state read this action was planned from. The action is refused with `stale_revision`, before any input is delivered, when a later read of the same window saw the tree change or the driver has no revision for the window. It covers changes a read has observed: the driver does not watch the window between reads. Minimum: 0. |

**Example arguments**

```json
{"from_x":100,"from_y":200,"to_x":100,"to_y":200}
```

### `scroll`

Effect: mutating. Platforms: macOS, Linux, Windows.




**macOS**



Scroll the target pid.
- Targeted wheel: pass `element_token` (preferred) or window-local `x, y`. Sends a real wheel event at that point, so it scrolls whatever is under it. The only way to scroll nested `overflow:auto` regions in web views.
- Keystroke: no target, just pid + direction. PageDown/PageUp (by='page') or arrows (by='line') on the focused scroller.

Electron/Chromium windows drop background wheel events: there a background scroll reveals the content just past the edge of the scroll container under the target through accessibility (about `amount` notches); `delivery_mode:"foreground"` is the fallback.
`amount` is wheel notches (targeted) or key repetitions (keystroke).

**macOS parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `amount` | `integer` |  | Wheel notches or key repetitions, clamped to the maximum. Default 3. Range: 1 to 50. |
| `delivery_mode` | `"background" \| "foreground"` |  | Default "background": no fronting or focus steal. "foreground": briefly front the window, act, restore the prior app; last resort when background did not land. |
| `pid` | `integer` |  | Target process ID. Required unless scope is "desktop" or element_token is supplied. |
| `post_action_wait` | `"default" \| "none"` |  | "none" returns without waiting up to 300 ms for a new window, menu, dialog or foreground change; a change seen later is reported on the next action's result. |
| `scope` | `"window" \| "desktop"` | `"window"` | "desktop" with x,y and no pid/window_id uses get_desktop_state coordinates; it always uses the real pointer, so it refuses an explicit delivery_mode "background" (omit delivery_mode or pass "foreground"). |
| `window_id` | `integer` |  | Window ID. Required with x/y; optional with element_token. |
| `x` | `number` |  | Window-local screenshot X (get_window_state PNG). With y, wheel-scrolls at that point; needs window_id. |
| `y` | `number` |  | Window-local screenshot Y. |






**Linux**



Scroll the target pid's focused region via XSendEvent Button4/5. direction required; by defaults to line, amount defaults to 3.

**Linux parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `amount` | `integer` |  | Number of scroll steps. Default: 3. Range: 1 to 50. |
| `coordinate_frame` | `"window" \| "desktop"` |  | Frame of x/y (and from_x/from_y/to_x/to_y). Default "window": window-local screenshot pixels as returned by get_window_state. "desktop": full-screen pixels as returned by get_desktop_state, translated to the target window. Passing scope:"desktop" together with pid/window_id means the same thing. |
| `cursor_id` | `string` |  | Optional multi-cursor instance id. Default: 'default'. |
| `delivery_mode` | `"background" \| "foreground"` | `"background"` | Input delivery mode. 'background' (default) never activates or raises the target window. On X11 it injects via XTEST / the XInput2 master pointer (no focus steal). On Wayland it goes through libei + xdg-desktop-portal, which injects to the compositor's input focus: Wayland's security model has no per-window background targeting, so a specific non-focused window cannot be aimed at; when no libei backend is available the tool returns a structured background_unavailable error. 'foreground' is the explicit escalation: activate the target (X11 _NET_ACTIVE_WINDOW; Wayland compositor activate), inject, then restore the prior active window; a brief focus swap unless the target was already active. Matches the macOS / Windows delivery_mode surface. |
| `pid` | `integer` |  | Target process ID. Required unless scope is "desktop" or element_token is supplied (the token carries the pid). |
| `scope` | `"window" \| "desktop"` | `"window"` | Use "desktop" with x,y and no pid/window_id for get_desktop_state screen coordinates; it always uses the real pointer, so it refuses an explicit delivery_mode "background" (omit delivery_mode or pass "foreground"). Default "window". |
| `window_id` | `integer` |  | Window id from list_windows. Required with x/y; optional with element_token (the token carries it). |
| `x` | `number` |  | Window-local screenshot-pixel X of the scroll target. Pass with y and without element_token. |
| `y` | `number` |  | Window-local screenshot-pixel Y of the scroll target. Pass with x and without element_token. |






**Windows**



Scroll the target pid's focused region.

Windows transport: WM_VSCROLL / WM_HSCROLL posted to the window; the same events the OS sends when scrollbars or trackpads scroll, so any window that handles scrollbars correctly responds to this. Swift uses synthesized keystrokes (PageDown / arrow keys) via auth-signed SLEventPostToPid; both approaches reach backgrounded windows.

Mapping: `by: "page"` → SB_PAGEDOWN/UP/LEFT/RIGHT × amount; `by: "line"` → SB_LINEDOWN/UP/LEFT/RIGHT × amount.

Note: `element_token` is accepted for cross-platform parity but currently no-op on Windows (UIA SetFocus not wired up yet; same caveat as `press_key`).

**Windows parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `amount` | `integer` |  | Number of scroll ticks. Default 3. Range: 1 to 50. |
| `delivery_mode` | `"background" \| "foreground"` |  | Input delivery mode. 'background' (default) never swaps foreground: it routes through UIA Invoke / PostMessage and the window is never raised. For targets whose input stack silently drops posted events (Chromium/Electron content, GTK buttons, VCL/LibreOffice accelerators) the tool returns a structured background_unavailable error rather than fronting. 'foreground' is the explicit escalation: a brief SetForegroundWindow swap + SendInput, restoring the prior foreground afterward. IMPORTANT: 'background' is not a hint to weigh; it is the mandatory first attempt. Do NOT pass 'foreground' preemptively because a target 'looks like' GTK/Chromium/Electron; the DRIVER decides when background is impossible and tells you so via a background_unavailable error (or a verified no-op). Only THEN re-issue the same action with 'foreground'. The lists above are the driver's detectors, not a checklist for you to front on a guess: fronting up-front needlessly steals the user's focus and is a bug, not a shortcut. Matches the macOS delivery_mode surface. |
| `pid` | `integer` |  | Target process ID for window scope. Optional with element_token (the token carries the pid). Omit with scope=desktop for screen-absolute coordinates from get_desktop_state. |
| `scope` | `"window" \| "desktop"` | `"window"` | Use "desktop" with x,y and no pid/window_id for screen-absolute coordinates from get_desktop_state; it always uses the real pointer, so it refuses an explicit delivery_mode "background" (omit delivery_mode or pass "foreground"). Default "window". |
| `window_id` | `integer` |  | HWND of the target window. Omit when element_token is supplied; otherwise auto-resolves the pid's first visible window. |
| `x` | `number` |  | With pid/window_id: window-local screenshot X used to target a nested scroll surface in foreground mode. Without pid/window_id: screen-absolute X for desktop scope. Must be paired with y. |
| `y` | `number` |  | With pid/window_id: window-local screenshot Y used to target a nested scroll surface in foreground mode. Without pid/window_id: screen-absolute Y for desktop scope. Must be paired with x. |






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `by` | `"line" \| "page"` |  | Scroll granularity. Default: line. |
| `direction` | `"up" \| "down" \| "left" \| "right"` | required | Scroll direction. |
| `element_token` | `string` |  | Element handle `<snapshot_id>:<row>` from get_window_state: row `[11]` of snapshot s0000002a is "s0000002a:11". |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |
| `target` | `object` |  | Preferred per-call target: an exact window (`kind="window"`, `pid`, `window_id`) or the primary desktop (`kind="desktop"`, `display_id="primary"`). |
| `target.display_id` | `string` |  |  |
| `target.kind` | `"window" \| "desktop"` |  |  |
| `target.pid` | `integer` |  | Minimum: 0. |
| `target.window_id` | `integer` |  | Minimum: 0. |
| `ui_tree_revision` | `integer` |  | The `ui_tree_revision` of the get_window_state read this action was planned from. The action is refused with `stale_revision`, before any input is delivered, when a later read of the same window saw the tree change or the driver has no revision for the window. It covers changes a read has observed: the driver does not watch the window between reads. Minimum: 0. |

**Example arguments**

```json
{"direction":"up"}
```

### `move_cursor`

Effect: mutating, idempotent. Platforms: macOS, Linux, Windows.




**macOS**



Move a cursor to (x, y). With target &#123;kind: "window", pid, window_id&#125;, x/y are window screenshot pixels (as for click) and only the agent cursor moves there; in a background app it also hovers through a route that leaves the real pointer alone where one exists (AXShowAlternateUI on the element under the point, or an Electron page) and says so. Without a target, moves only the agent cursor overlay, in screen points. Other macOS hover and tooltips follow the real pointer, so most background apps see no hover; for a web page in Chrome, Edge or Brave use browser_pointer hover instead. With scope=desktop, moves the user's real OS pointer in native get_desktop_state screenshot coordinates; over a window of an app that is not in front it refuses unless delivery_mode is "foreground".

**macOS parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `delivery_mode` | `"background" \| "foreground"` |  | Desktop scope only. Default "background": refuses, before moving anything, when the point is over a window of an app that is not in front, since that would move the user's pointer. "foreground": move the real pointer anyway; only when nobody is using this screen or the user agreed. |
| `scope` | `"window" \| "desktop"` | `"window"` | "window" (default) moves only the agent cursor overlay; "desktop" moves the real OS pointer. |
| `x` | `number` | required | Destination X. Window target: window screenshot pixels. No target: screen points for the agent cursor overlay. Desktop scope: native get_desktop_state screenshot pixels. |






**Linux**



Move the synthetic agent cursor without changing the user's pointer. With target &#123;kind: "window", pid, window_id&#125;, x/y are window screenshot pixels (as for click); on Hyprland the background app is also hovered through Cua's own input seat, so hover styles, hover-only controls and tooltips appear while the user's pointer stays put, and the result says whether the app saw the hover (hover_delivered). Without a target, x/y are screen coordinates for the overlay only. Only an explicit scope=desktop request moves the real OS pointer in get_desktop_state coordinates.

**Linux parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `scope` | `"window" \| "desktop"` | `"window"` | "window" (default) moves only the agent cursor overlay; "desktop" moves the real OS pointer. |
| `x` | `number` | required | Destination X. Window target: window screenshot pixels. No target: screen coordinates of the agent cursor overlay. Desktop scope: get_desktop_state screenshot pixels. |






**Windows**



Move the agent cursor overlay to (x, y). Does NOT move the real mouse cursor.

**Windows parameters**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `scope` | `"window" \| "desktop"` |  | desktop moves the real OS pointer; window moves only the agent overlay. |
| `x` | `number` | required | Destination X. Window scope: screen coordinates of the agent cursor overlay. Desktop scope: get_desktop_state screenshot pixels. |






**Parameters on every platform**

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `cursor_id` | `string` |  | Cursor instance to move. Default: 'default'. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |
| `target` | `object` |  | Preferred per-call target: an exact window (`kind="window"`, `pid`, `window_id`) or the primary desktop (`kind="desktop"`, `display_id="primary"`). |
| `target.display_id` | `string` |  |  |
| `target.kind` | `"window" \| "desktop"` |  |  |
| `target.pid` | `integer` |  | Minimum: 0. |
| `target.window_id` | `integer` |  | Minimum: 0. |
| `y` | `number` | required | Destination Y, in the same space as x. |

**Example arguments**

```json
{"x":100,"y":200}
```

### `mouse_button_down`

Press and hold a mouse button at (x,y) via background X11 delivery. Does not release the button; pair with mouse_drag / mouse_button_up. Returns the current held-button state.

Effect: destructive. Platforms: Linux.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `button` | `"left" \| "right" \| "middle"` |  | Mouse button. Default "left". |
| `coordinate_frame` | `"window" \| "desktop"` |  | Frame of x/y (and from_x/from_y/to_x/to_y). Default "window": window-local screenshot pixels as returned by get_window_state. "desktop": full-screen pixels as returned by get_desktop_state, translated to the target window. Passing scope:"desktop" together with pid/window_id means the same thing. |
| `cursor_id` | `string` |  | Optional multi-cursor instance id. Default: 'default'. |
| `from_zoom` | `boolean` |  | Set true after a zoom call to auto-translate zoom-image pixel coordinates back to full-window space. |
| `pid` | `integer` | required | Target process ID. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. When both are present, session takes precedence over cursor_id. |
| `window_id` | `integer` | required | Window id from list_windows. |
| `x` | `number` | required | Window-local pixel X of the target window's own get_window_state screenshot (0..screenshot_width). For get_desktop_state pixels pass scope:"desktop" (or coordinate_frame:"desktop"). |
| `y` | `number` | required | Window-local pixel Y of the target window's own get_window_state screenshot (0..screenshot_height); see x. |

**Example arguments**

```json
{"pid":1,"window_id":1,"x":100,"y":200}
```

### `mouse_button_up`

Release a previously-held mouse button via background X11 delivery. If x/y are omitted, releases at the last held position. Returns the current held-button state.

Effect: destructive. Platforms: Linux.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `coordinate_frame` | `"window" \| "desktop"` |  | Frame of x/y (and from_x/from_y/to_x/to_y). Default "window": window-local screenshot pixels as returned by get_window_state. "desktop": full-screen pixels as returned by get_desktop_state, translated to the target window. Passing scope:"desktop" together with pid/window_id means the same thing. |
| `cursor_id` | `string` |  | Optional multi-cursor instance id. Default: 'default'. |
| `from_zoom` | `boolean` |  | Set true after a zoom call to auto-translate zoom-image pixel coordinates back to full-window space. |
| `pid` | `integer` |  | Optional process ID; must match the held button's target. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. When both are present, session takes precedence over cursor_id. |
| `window_id` | `integer` |  | Optional window id; must match the held button's target. |
| `x` | `number` |  | Window-local pixel X of the target window's own get_window_state screenshot (0..screenshot_width). For get_desktop_state pixels pass scope:"desktop" (or coordinate_frame:"desktop"). |
| `y` | `number` |  | Window-local pixel Y of the target window's own get_window_state screenshot (0..screenshot_height); see x. |

### `mouse_drag`

Move a previously-held mouse button to a new point via background X11 delivery. Requires an active mouse_button_down state; does not release the button. Returns the updated held-button state.

Effect: destructive. Platforms: Linux.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `cursor_id` | `string` |  | Optional multi-cursor instance id. Default: 'default'. |
| `duration_ms` | `integer` |  | Total drag duration. Default: 500. Range: 0 to 10000. |
| `from_zoom` | `boolean` |  | Set true after a zoom call to auto-translate zoom-image pixel coordinates back to full-window space. |
| `pid` | `integer` |  | Optional process ID; must match the held button's target. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. When both are present, session takes precedence over cursor_id. |
| `steps` | `integer` |  | Intermediate MotionNotify events. Default: 20. Range: 1 to 200. |
| `window_id` | `integer` |  | Optional window id; must match the held button's target. |
| `x` | `number` | required | Window-local pixel X of the target window's own get_window_state screenshot (0..screenshot_width). For get_desktop_state pixels pass scope:"desktop" (or coordinate_frame:"desktop"). |
| `y` | `number` | required | Window-local pixel Y of the target window's own get_window_state screenshot (0..screenshot_height); see x. |

**Example arguments**

```json
{"x":100,"y":200}
```

### `parallel_mouse_drag`

Run multiple mouse drag gestures concurrently via Linux MPX/XI2 virtual master pointers. Each drag item runs on its own session-scoped master pointer (true same-window concurrent draws on X11). Each item presses once, glides continuously through its whole path, and releases once: one smooth held drag, not a chain of clicks. A path is given either as a straight segment (from_x/from_y → to_x/to_y) or as a function `fn` = y(x) sampled over [x_from, x_to] in window-local pixels (e.g. fn:"x" is a diagonal, fn:"300+120*sin(x/40)" a sine wave). Functions support + - * / ^, sin/cos/tan, sqrt, abs, exp, ln, pi, e.

Effect: destructive. Platforms: Linux.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `drags` | `object[]` | required | Two or more drag gestures to run concurrently, each on its own virtual master pointer. Items: 2 to any. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |

**Example arguments**

```json
{"drags":[{"session":"<session>","window_id":1},{"session":"<session>","window_id":1}]}
```

## Agent cursor tools

Show, animate and style the agent cursor.

### `set_agent_cursor_enabled`

Show or hide the agent cursor owned by a session.

Effect: mutating, idempotent. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `enabled` | `boolean` | required | `true` shows the session's agent cursor overlay; `false` hides it. |
| `session` | `string` | required | Public label of the session that owns the cursor. |

**Example arguments**

```json
{"session":"<session>","enabled":false}
```

### `set_agent_cursor_motion`

Configure the movement style, timing, effects and visibility timing for a session cursor.

Effect: mutating, idempotent. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `arc_flow` | `number` |  | Added to the arc asymmetry of `signature_arc`, `spring_settle` and `comet_swoop`: positive moves the apex toward the destination. Clamped to -1..1 (default 0). |
| `arc_size` | `number` |  | Scales the arc of `signature_arc`, `spring_settle` and `comet_swoop`: 0.25 (default) keeps the style's arc, 0 is a straight line, 0.5 doubles it. Clamped to 0..1. |
| `dwell_after_click_ms` | `number` |  | Pause after a click animation, in milliseconds. Clamped to 0..5000 (default 80). |
| `effects` | `object` |  | Turn effects on or off. Omit a field to keep it; `"default"` restores the style default. |
| `effects.glow` | `"on" \| "off" \| "default"` |  | Soft glow around the cursor that grows with speed. |
| `effects.magnet` | `"on" \| "off" \| "default"` |  | Target glow when the `magnetic` style locks on. |
| `effects.ripple` | `"on" \| "off" \| "default"` |  | Ring that expands from the hotspot on click. |
| `effects.squish` | `"on" \| "off" \| "default"` |  | Brief scale-down of the cursor on click. |
| `effects.trail` | `"on" \| "off" \| "default"` |  | Short fading trail behind the cursor. |
| `end_handle` | `number` |  | Arc control-point offset from the end, as a fraction of the distance, for `signature_arc`, `spring_settle` and `comet_swoop`. Clamped to 0..1 (default 0.3). |
| `glide_duration_ms` | `number` |  | Move duration in milliseconds for `fixed` timing (1430 ms when 0, the default). A nonzero value with `native` or the default `steady` timing also fixes the duration. Clamped to 0..5000. |
| `idle_hide_ms` | `number` |  | Hide the cursor after this many idle milliseconds; 0 never hides it. Clamped to 0..60000 (default 15000). |
| `session` | `string` | required | Public label of the session that owns the cursor. Omitted or null motion fields keep their current value. |
| `spring` | `number` |  | Arrival spring damping for `classic`: 1 is critically damped, 0.3 is bouncy. Clamped to 0.3..1 (default 0.72). |
| `start_handle` | `number` |  | Arc control-point offset from the start, as a fraction of the distance, for `signature_arc`, `spring_settle` and `comet_swoop`. Clamped to 0..1 (default 0.3). |
| `style` | `"signature_arc" \| "spring_settle" \| "magnetic" \| "comet_swoop" \| "adaptive" \| "classic"` |  | Trajectory style. `signature_arc` (default) is one arc with a small follow-through; `spring_settle` lands with one soft bounce; `magnetic` is pulled into the target; `comet_swoop` is a wide arc with a short trail; `adaptive` picks a careful approach for small targets and a swoop for long moves; `classic` is the previous Dubins glide. When the theme's reduced motion is on, every move is a short straight glide with no effects. |
| `timing` | `"native" \| "fitts" \| "fixed" \| "relaxed" \| "steady" \| "calm" \| "deliberate"` |  | `steady` (default) keeps the style's timing but makes every move take at least 600 ms, with a gentler ease; `relaxed` and `calm` do the same with a 450 or 750 ms floor. `native` uses the style's own timing; `fitts` scales the move time with distance and target size; `deliberate` is a slower Fitts curve (450..1300 ms); `fixed` uses glide_duration_ms (1430 ms when 0). |
| `turn_radius` | `number` |  | Minimum turning radius of the `classic` glide path, in points; smaller turns tighter. Clamped to 1..1000 (default 80). |

**Example arguments**

```json
{"session":"<session>"}
```

### `set_agent_cursor_theme`

Select an already-installed cursor theme for a session.

Effect: mutating, idempotent. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `reduced_motion` | `"auto" \| "on" \| "off"` | `"auto"` | Theme animation policy: `on` uses the theme's reduced-motion frames, `off` always animates, `auto` (default) leaves the choice to the host. |
| `session` | `string` | required | Public label of the session that owns the cursor. |
| `theme_id` | `string` | required | Id of an installed cursor theme (see `cua-driver cursor-theme list`). |

**Example arguments**

```json
{"session":"<session>","theme_id":"<theme_id>"}
```

### `set_agent_cursor_badge`

Show or hide the session label text beneath a session's cursor.

Effect: mutating, idempotent. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `session` | `string` | required | Public label of the session that owns the cursor. |
| `show_session_label` | `boolean` | required | `false` hides the session label text beneath the cursor, including its initial and hover reveals; `true` shows it again with a fresh reveal. The cursor and its delivery and target chips still show. The session's name is unchanged. |

**Example arguments**

```json
{"session":"<session>","show_session_label":false}
```

### `get_agent_cursor_state`

Return the session cursor's theme, semantic playback, position, visibility, motion, and badge settings.

Effect: read-only, idempotent. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `session` | `string` | required | Public label of the session whose cursor to inspect. |

**Example arguments**

```json
{"session":"<session>"}
```

## Page tools

Read and act on web pages, and prepare and navigate browsers.

### `page`

Read-only legacy browser compatibility tool: read a page's text or query its DOM. Prefer get_browser_state and the typed browser_* tools for exact targeting, endpoint ownership, and consent; use this tool to read Safari and Firefox pages, which the typed tools do not cover. It cannot run JavaScript, click, or type: those page actions were removed, so act with the browser_* tools. Supports Chrome, Brave, Edge, Safari (via AppleScript on macOS), Electron apps (via CDP), Chromium/Firefox on Windows (via UIA), and WKWebView/Tauri/AT-SPI fallbacks.

Actions:
- get_text: Extract visible text from the page. On macOS, structuredContent.source identifies javascript, cdp, or ax_fallback; a successful AX fallback preserves the triggering error and truncation state in structuredContent.
- query_dom: Find elements matching a CSS selector, with the same macOS fallback metadata contract as get_text. The macOS AX fallback applies only `*` (or a blank selector) and bare tag selectors and refuses any other selector instead of returning every element.

Effect: mutating. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `action` | `"get_text" \| "query_dom"` | required | Action to perform. |
| `attributes` | `string[]` |  | Element attributes to include in query_dom results. |
| `css_selector` | `string` |  | CSS selector for query_dom (e.g. 'a', 'button', 'input', 'h1'-'h6', 'p', 'img', 'select', '*'). |
| `pid` | `integer` |  | Target process ID. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. |
| `window_id` | `integer` |  | Target window ID from list_windows. |

**Example arguments**

```json
{"action":"get_text"}
```

### `get_browser_state`

Read-only browser inspection. Mode 1 (bind): pass pid + window_id of a native browser window to classify it, correlate it to a CDP target (exact-or-refuse), and mint a session-scoped target id plus tab ids. Mode 2 (snapshot): pass target_id + tab_id. The dom_refs_v1 compatibility format returns composed DOM refs. semantic_v2 joins accessibility, DOM, layout, and viewport state; ranks visible content before retained/offscreen state; and returns a semantic outline, typed action refs, content refs, scoped reads, and opaque continuation. Never performs setup: a browser that is not attached yet refuses with browser_consent_required or browser_requires_setup, and detail.next_call names the browser_prepare call that attaches it. Use this route for any web page in Chrome, Edge or Brave; desktop pointer tools move the user's pointer. Setup and recovery: `get_guide({topic:"browser"})`.

Effect: read-only, idempotent. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `continuation` | `string` |  | Opaque continuation minted by an earlier semantic_v2 response. |
| `include_screenshot` | `boolean` | `false` | Capture the exact tab viewport through CDP without selecting the tab or foregrounding its native window. Snapshot mode only. The request refuses if capture cannot be completed. |
| `include_snapshot` | `boolean` | `true` | Snapshot mode only. false returns just the requested screenshot: no DOM walk, no refs, and the tab's current snapshot and refs stay valid. Requires include_screenshot:true; refuses with snapshot_format, scope_ref, query, or continuation. |
| `max_image_dimension` | `integer` |  | Long-edge cap for the requested screenshot, in pixels. Omitted or 0 returns the native viewport resolution. pixel_to_css_scale_x/y describe the delivered image. Requires include_screenshot:true. Minimum: 0. |
| `pid` | `integer` |  | Native browser process id (bind mode). |
| `query` | `string` |  | Read-only semantic match over role, accessible name, and visible text. |
| `scope_ref` | `string` |  | Current semantic/content ref whose subtree should be observed. |
| `screenshot_clip` | `object` |  | Capture only this region of the viewport, in viewport CSS pixels from its top-left corner (the space of pixel_to_css_scale_x/y and browser_pointer). A region running past the right or bottom edge is cut to the viewport and reported with clip_clamped:true. A region with no visible part refuses. Requires include_screenshot:true. |
| `screenshot_clip.height` | `number` |  | Height in CSS px, greater than 0. |
| `screenshot_clip.width` | `number` |  | Width in CSS px, greater than 0. |
| `screenshot_clip.x` | `number` |  | Left edge, CSS px from the viewport's left. Minimum: 0. |
| `screenshot_clip.y` | `number` |  | Top edge, CSS px from the viewport's top. Minimum: 0. |
| `screenshot_format` | `"png" \| "jpeg"` |  | Encoding of the requested screenshot: "png" (default) or "jpeg". Requires include_screenshot:true. |
| `screenshot_quality` | `integer` |  | JPEG quality, 1-95, with screenshot_format:"jpeg" only. Default 85. Range: 1 to 95. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. Browser targets, tabs, and refs belong to the resolved lifecycle session. |
| `snapshot_format` | `"dom_refs_v1" \| "semantic_v2"` |  | Versioned snapshot contract. dom_refs_v1 remains the compatibility default. |
| `tab_id` | `string` |  | Opaque tab id from get_browser_state (session-scoped). |
| `target_id` | `string` |  | Opaque browser target id minted by get_browser_state (session-scoped; never a CDP id). |
| `window_id` | `integer` |  | Native window id owned by pid (bind mode). |

### `browser_prepare`

Attach the browser tools to a browser. For a page in the user's running Chrome, Edge or Brave, call it once with pid, window_id, session and strategy &#123;"kind":"existing_profile"&#125; when get_browser_state refuses with browser_consent_required or browser_requires_setup; then call get_browser_state again and act with browser_click, browser_type or browser_pointer. It attaches, or refuses with nothing changed and says why. Explicitly prepare an owned DevTools endpoint for a browser. pid is required for an existing process or existing-profile attachment, and optional only for allow_launch=true with an isolated profile. Existing endpoints are detected without side effects. Acting setup for an isolated profile follows the runtime permission mode and optional capability manifest. It requires allow_launch=true, launches a separate browser, and never copies, modifies, or terminates the requested user profile. Without pid, only a platform-attested system Chrome/Edge installation (or a root-owned package payload on Linux) is eligible; redirects and user-controlled locations fail closed. Existing-profile attachment is explicit and follows the runtime's immutable permission mode: standard requires an explicit --grant existing-profile launch grant or an embedding authorization host, bounded requires a launch-approved exact resource manifest, and unrestricted requires explicit trusted startup risk acceptance. Ordinary MCP transport approval never proves profile authorization. On proven platforms, an authorized request also permits one bounded exact-window setup: open the recognized browser product's fixed remote-debugging page, toggle its uniquely matched per-instance checkbox, prove the PID-owned loopback endpoint, and close the temporary tab. Every visible effect is reported; ambiguity is refused. Where attaching would bring the browser in front of the user's app (macOS Chrome shows its own remote-debugging prompt in front whenever the driver opens a new browser connection; sessions for the same browser share one approved connection, kept for up to 30 minutes idle and 8 hours in total, so later sessions do not prompt again), existing-profile attachment refuses with background_unavailable unless delivery_mode is "foreground" (the app that was in front is brought back afterwards) or the browser window is on another Space than the user's, where it attaches in the background while the driver reverts the browser's own brief activations. A driver-owned isolated launch result carries an advisory lifecycle object: the browser process ends with the calling session after idle_expires_in_seconds without session activity, an isolated_named profile persists after the session and an isolated_new profile does not, and explicit end, disconnect, revocation or shutdown end it earlier. Setup and recovery: `get_guide({topic:"browser"})`.

Effect: destructive. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `allow_launch` | `boolean` |  | Allow a separate driver-owned isolated Chromium process to be launched (default false). |
| `delivery_mode` | `"background" \| "foreground"` | `"background"` | Existing-profile attachment only. background (default) attaches in the background when the browser window is on another Space than the user's, and otherwise refuses with background_unavailable, before any visible effect, where attaching would bring the browser in front of the user's app. foreground accepts that, for a screen nobody else is using or when the user agreed; the app that was in front is brought back afterwards. |
| `pid` | `integer` |  | Browser process id to prepare. Required except for a driver-owned isolated_new/isolated_named launch with allow_launch=true. |
| `profile` | `object` |  | Driver-owned isolated Chromium profile to launch with allow_launch=true. mode=isolated_new creates a fresh throwaway profile; mode=isolated_named reuses the named driver-owned profile. Never an existing user profile. |
| `profile.mode` | `"isolated_new" \| "isolated_named"` |  |  |
| `profile.name` | `string` |  | Required only for isolated_named; 1-64 path-safe ASCII characters. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. Browser targets, tabs, and refs belong to the resolved lifecycle session. |
| `strategy` | `object` |  | Attach to an already-running browser instead of launching one. Pass an object, &#123;"kind":"existing_profile"&#125;, not a string. kind=existing_profile attaches to the user's running profile at pid/window_id under the runtime's profile authorization. |
| `strategy.kind` | `"existing_profile"` |  |  |
| `window_id` | `integer` |  | Exact native window approval anchor; required for strategy.kind=existing_profile. |

### `browser_navigate`

Navigate one tab of an exactly-bound browser target to a new URL (http/https/about only). Refused for heuristic bindings. Navigation invalidates all p&lt;snapshot&gt;:&lt;index&gt; refs for the tab.

Effect: mutating. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. Browser targets, tabs, and refs belong to the resolved lifecycle session. |
| `tab_id` | `string` | required | Opaque tab id from get_browser_state (session-scoped). |
| `target_id` | `string` | required | Opaque browser target id minted by get_browser_state (session-scoped; never a CDP id). |
| `url` | `string` | required | Destination URL (http:, https:, or about:). |

**Example arguments**

```json
{"target_id":"<target_id>","tab_id":"<tab_id>","url":"<url>"}
```

### `browser_motion_policy`

Apply or clear the standard prefers-reduced-motion media emulation for one exactly-bound driver-owned browser tab. This is an explicit experimental performance/accessibility policy: it does not inject CSS, freeze timers, video, canvas, or WebGL, and refuses existing user profiles in v0.

Effect: mutating, idempotent. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `mode` | `"reduce" \| "default"` | required | reduce emulates prefers-reduced-motion: reduce; default clears the emulated media-feature override. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. Browser targets, tabs, and refs belong to the resolved lifecycle session. |
| `tab_id` | `string` | required | Opaque tab id from get_browser_state (session-scoped). |
| `target_id` | `string` | required | Opaque browser target id minted by get_browser_state (session-scoped; never a CDP id). |

**Example arguments**

```json
{"target_id":"<target_id>","tab_id":"<tab_id>","mode":"reduce"}
```

## Browser input tools

Exact browser input over CDP: clicks, typing, pointer, dialogs, files and downloads.

### `browser_click`

Click a page element (by ref) or viewport coordinates in an exactly-bound tab. Default route is trusted hardware-like input (Input.dispatchMouseEvent), and refuses where that route cannot preserve standalone-browser background posture unless delivery_mode="foreground" accepts that the browser window may activate (including Linux Chromium configurations whose trusted route cannot stay in the background; for example a browser inside a sandbox). input_route="dom_event" (synthetic pointer and mouse down/up/click sequence at the element's center, ref required) is used only when explicitly requested; it proves dispatch, not control activation, because trust-gated controls may ignore synthetic events. If a click's handler opens a page-owned JavaScript dialog, on either route, the call returns at once with a dialog block (present, kind, dialog_id) to pass to browser_dialog. Refused while a page-owned dialog is open on the tab, and for heuristic bindings.

Effect: mutating. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `delivery_mode` | `"background" \| "foreground"` | `"background"` | background (default) refuses trusted input where it would activate the browser window, including Linux Chromium and macOS Chromium configurations whose trusted route cannot stay in the background. foreground accepts that activation, for a browser whose window nobody else is using (for example inside a sandbox). |
| `input_route` | `"trusted" \| "dom_event"` |  | "trusted" (default): Input.dispatchMouseEvent. It refuses rather than foregrounding a standalone browser. "dom_event": synthetic full-background DOM click, only when explicitly requested. Its effect is confirmed when the target's own state changes or the click's handlers change the page; otherwise refresh page state and verify the expected postcondition. |
| `ref` | `string` |  | Page element ref in the p&lt;snapshot&gt;:&lt;index&gt; namespace from get_browser_state. Refs are invalidated by navigation and by newer snapshots of the same tab. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. Browser targets, tabs, and refs belong to the resolved lifecycle session. |
| `tab_id` | `string` | required | Opaque tab id from get_browser_state (session-scoped). |
| `target_id` | `string` | required | Opaque browser target id minted by get_browser_state (session-scoped; never a CDP id). |
| `x` | `number` |  | Viewport x (CSS px): alternative to ref. |
| `y` | `number` |  | Viewport y (CSS px): alternative to ref. |

**Example arguments**

```json
{"target_id":"<target_id>","tab_id":"<tab_id>"}
```

### `browser_type`

Type text into an exactly-bound tab via the Input domain. mode="insert_text" (default) uses Input.insertText; mode="keystrokes" dispatches per-character key events. Both insert at the caret, so typing into a field that already holds text appends to it; pass replace=true to set the field instead, or to clear it by typing an empty string. On a single-line input, a trailing newline is pressed as a real Enter (key, code, keyCode 13) after the text and the result reports enter_pressed; a textarea or contenteditable keeps it as content. Pass a ref to an editable element from the latest snapshot. A ref is required; heuristic bindings are refused.

Effect: mutating. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `mode` | `"insert_text" \| "keystrokes"` |  | insert_text (default): bulk Input.insertText. keystrokes: per-character Input.dispatchKeyEvent. |
| `ref` | `string` | required | Page element ref in the p&lt;snapshot&gt;:&lt;index&gt; namespace from get_browser_state. Refs are invalidated by navigation and by newer snapshots of the same tab. |
| `replace` | `boolean` |  | false (default): insert at the caret, appending to whatever the field already holds. true: select the element's whole content first so the text replaces it; with an empty text this clears the field. Replacement goes through the selection, so beforeinput/input still fire and framework state stays consistent. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. Browser targets, tabs, and refs belong to the resolved lifecycle session. |
| `tab_id` | `string` | required | Opaque tab id from get_browser_state (session-scoped). |
| `target_id` | `string` | required | Opaque browser target id minted by get_browser_state (session-scoped; never a CDP id). |
| `text` | `string` | required | Text to type. End it with \n to press Enter after the text on a single-line input. |

**Example arguments**

```json
{"target_id":"<target_id>","tab_id":"<tab_id>","ref":"<ref>","text":"<text>"}
```

### `browser_select`

Select one option of a native HTML &lt;select&gt; ref on an exactly-bound tab without opening its popup. Pass exactly one of label or value; exactly one option must equal it. Refuses non-native, multiple-selection, and disabled selects, disabled options, and zero or ambiguous matches before changing anything. A change dispatches bubbling input and change events; they are synthetic, so verify the page accepted the selection. Selecting the option that is already selected dispatches no events.

Effect: mutating. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `label` | `string` |  | Exact visible label of the option to select. |
| `ref` | `string` | required | Page element ref in the p&lt;snapshot&gt;:&lt;index&gt; namespace from get_browser_state. Refs are invalidated by navigation and by newer snapshots of the same tab. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. Browser targets, tabs, and refs belong to the resolved lifecycle session. |
| `tab_id` | `string` | required | Opaque tab id from get_browser_state (session-scoped). |
| `target_id` | `string` | required | Opaque browser target id minted by get_browser_state (session-scoped; never a CDP id). |
| `value` | `string` |  | Exact value attribute of the option to select. |

**Example arguments**

```json
{"target_id":"<target_id>","tab_id":"<tab_id>","ref":"<ref>"}
```

### `browser_pointer`

Perform hover, right-click, double-click, scroll, or drag in an exactly-bound browser tab. Semantic refs must declare pointer for hover, right-click, double-click, and drag; scroll accepts a scroll or pointer capability. The trusted route uses CDP Input events and refuses if standalone background posture cannot be preserved. The explicit dom_event route requires a page ref and synthesizes full-background DOM events. Never activates or brings a tab to the foreground.

Effect: mutating. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `action` | `"hover" \| "right_click" \| "double_click" \| "scroll" \| "drag"` | required | Pointer gesture. scroll needs delta_x or delta_y; drag needs destination_ref or to_x/to_y. |
| `delivery_mode` | `"background" \| "foreground"` | `"background"` | background (default) refuses trusted input where it would activate the browser window, including Linux Chromium and macOS Chromium configurations whose trusted route cannot stay in the background. foreground accepts that activation, for a browser whose window nobody else is using (for example inside a sandbox). |
| `delta_x` | `number` |  | Horizontal scroll delta in CSS pixels. |
| `delta_y` | `number` |  | Vertical scroll delta in CSS pixels. |
| `destination_ref` | `string` |  | Drag destination page ref in the exact same frame. |
| `input_route` | `"trusted" \| "dom_event"` | `"trusted"` | trusted sends CDP Input events; dom_event synthesizes DOM events in the page and requires ref. |
| `ref` | `string` |  | Origin page ref. Alternative to x/y. |
| `session` | `string` | required | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. This tool requires the label that owns its browser target, tab, and refs. |
| `tab_id` | `string` | required | Opaque tab id minted by get_browser_state. |
| `target_id` | `string` | required | Opaque target id minted by get_browser_state. |
| `to_x` | `number` |  | Drag destination viewport x in CSS pixels. |
| `to_y` | `number` |  | Drag destination viewport y in CSS pixels. |
| `x` | `number` |  | Origin viewport x in CSS pixels. |
| `y` | `number` |  | Origin viewport y in CSS pixels. |

**Example arguments**

```json
{"target_id":"<target_id>","tab_id":"<tab_id>","session":"<session>","action":"hover"}
```

### `browser_dialog`

Inspect or resolve a page-owned JavaScript alert, confirm, prompt, or beforeunload dialog on one exactly-bound tab. This never handles browser permission UI, extension UI, native dialogs, or file pickers. Inspect returns an opaque dialog_id; accept/dismiss require that exact current id. Resolution defaults to background delivery; Linux callers must explicitly request foreground delivery because Chromium's native modal cannot be resolved there without changing foreground posture.

Effect: mutating. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `action` | `"inspect" \| "accept" \| "dismiss"` | required | inspect returns the current dialog and its dialog_id; accept or dismiss resolves that exact dialog. |
| `delivery_mode` | `"background" \| "foreground"` | `"background"` | Requested foreground posture for accept/dismiss. Linux Chromium requires foreground; inspect is read-only. |
| `dialog_id` | `string` |  | Opaque current dialog generation returned by action=inspect. |
| `prompt_text` | `string` |  | Sensitive response text, valid only when accepting a prompt dialog. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. Browser targets, tabs, and refs belong to the resolved lifecycle session. |
| `tab_id` | `string` | required | Opaque tab id from get_browser_state (session-scoped). |
| `target_id` | `string` | required | Opaque browser target id minted by get_browser_state (session-scoped; never a CDP id). |

**Example arguments**

```json
{"target_id":"<target_id>","tab_id":"<tab_id>","action":"inspect"}
```

### `browser_set_input_files`

Assign one or more explicit absolute local files to an exact live &lt;input type=file&gt; ref through CDP. This bypasses native file pickers, rejects symlinks and non-regular files, and never returns local paths.

Effect: mutating. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `files` | `string[]` | required | Absolute paths of 1 to 32 local regular files to assign to the input. Items: 1 to 32. |
| `ref` | `string` | required | Page element ref in the p&lt;snapshot&gt;:&lt;index&gt; namespace from get_browser_state. Refs are invalidated by navigation and by newer snapshots of the same tab. |
| `session` | `string` |  | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. Browser targets, tabs, and refs belong to the resolved lifecycle session. |
| `tab_id` | `string` | required | Opaque tab id from get_browser_state (session-scoped). |
| `target_id` | `string` | required | Opaque browser target id minted by get_browser_state (session-scoped; never a CDP id). |

**Example arguments**

```json
{"target_id":"<target_id>","tab_id":"<tab_id>","ref":"<ref>","files":["<file>"]}
```

### `browser_download`

Trigger one download through an exact live browser ref and save it inside an explicitly approved directory. Requires MCP-host destructive-tool approval, refuses ambiguous or stale capabilities, and never returns the source URL, filename, or destination path.

Effect: destructive. Platforms: macOS, Linux, Windows.

| Parameter | Type | Default | Description |
| --- | --- | --- | --- |
| `destination_root` | `string` | required | Absolute, existing, canonical directory approved to receive the download. |
| `ref` | `string` | required | Live page ref whose activation initiates the download. |
| `session` | `string` | required | For multi-call work, prefer a short public session label and repeat it on every call that accepts it. This tool requires the label that owns its browser target, tab, and refs. |
| `tab_id` | `string` | required | Opaque exact tab id from get_browser_state. |
| `target_id` | `string` | required | Opaque exact browser target id from get_browser_state. |
| `timeout_ms` | `integer` | `30000` | How long to wait for the approved download to finish, in milliseconds. Defaults to 30000; raise it for downloads that legitimately take longer than 30 seconds. Range: 1 to 600000. |

**Example arguments**

```json
{"session":"<session>","target_id":"<target_id>","tab_id":"<tab_id>","ref":"<ref>","destination_root":"<destination_root>"}
```
