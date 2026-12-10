# ai-cli-session-monitor (`aw`)

在 macOS 终端里同时跑多个 AI CLI（Claude Code、Codex CLI、Antigravity CLI 等）时，用一个字符面板看清所有会话的状态和资源占用，按一下就跳到对应的窗口、标签页或分屏。跳转支持 [Ghostty](https://ghostty.org) 和系统自带的 Terminal.app。

A tiny TUI for macOS (Ghostty / Terminal.app) that lists every running AI coding CLI session (Claude Code, Codex CLI, Antigravity CLI, …) with its real status, memory and CPU, and jumps to its exact window / tab / split on click. Single Python file, no dependencies, ~15 MB RAM.

```
╭─ aw · AI 会话监控 ───────────────────────────────────────────────── 10:50:13 ─╮
│ 会话 4  ·  ● 待授权 1  ·  ○ 待输入 1  ·  ◐ 执行中 2                           │
├────────────────────────────────────────────────────────────────────────────────┤
│ #  会话                       目录          工具   状态       时长   内存   CPU│
│ 1  重构登录模块               web-app       claude ● 待授权  00:42   412M    0%│
│    └ 等待授权工具调用                                                         │
│ 2  给首页加暗色模式           blog          claude ○ 待输入  03:10   389M    0%│
│    └ 暗色模式已经加好了，切换按钮在右上角……                                   │
│ 3  补单元测试                 api           codex  ◐ 执行中  01:05   210M    8%│
│ 4  整理论文实验部分           paper         claude ◐ 执行中  12:31   437M   21%│
╰─ ↑↓ 选择 · 回车/数字/单击 跳转 · q 退出 ───────────────────────────────────────╯
```

## 特点

- **轻**：一个 Python 脚本，只用 macOS 自带的 `/usr/bin/python3`，无第三方依赖。面板常驻约 15 MB 内存、CPU 0.5% 以下；不开面板时不占任何资源。
- **真实状态，不靠猜**：直接读各工具自己写下的状态。
  - Claude Code：读 `~/.claude/sessions/<pid>.json`（busy / waiting / idle 以及等待原因），会话名、最近提问和回复取自会话记录。
  - Codex CLI：读 `~/.codex/sessions` 下的 rollout 日志（开始一轮 / 结束一轮 / 出错）。
  - Antigravity CLI（`agy`）：进程握着的 `presence/*.lock` 定位会话，读会话 SQLite 库里最后一步的状态，提问取自 `history.jsonl`。等授权不落盘，用"回合进行中 + 没有子进程 + CPU 低 + 十几秒没写盘"推测，并把待批准的命令显示在下一行。
  - Gemini CLI / Qwen Code：会话是 `~/.gemini/tmp/<项目>/chats/session-*.jsonl`（qwen 在 `~/.qwen/projects/<路径>/chats`），逐条增量落盘。最后一条是提问、或回复里带未完成的工具调用就是执行中；等授权不落盘，同样用进程启发式推测。格式按 v0.73 源码实现并用本地会话文件验证过状态机，未在真实长会话上跑过。
  - OpenCode：全局一个 SQLite（`~/.local/share/opencode/opencode.db`），按 session 表的 directory 对应到进程目录。最后一条消息是用户的、或助手的还没写完成时间就是执行中；等授权同样靠进程启发式。表结构按 1.19 实测，回合内的写盘行为未在真实会话上验证。
  - 其他工具（copilot、iflow、cursor-agent、droid、amp、aider、goose、crush）：自动发现、资源统计和跳转都可用，状态只有粗略的 CPU 启发（高就算执行中，否则显示未知）。给这些工具补真实状态只需要一个读状态文件的函数，欢迎带着状态文件样例提 issue。
- **自动发现**：扫描进程，不用登记；不管会话开在哪个终端、哪个窗口或标签页里都能找到。
- **精确跳转**：自动判断会话所在的终端，再通过它的 AppleScript 按 tty 定位，同一目录下开多个会话也不会跳错。
  - Ghostty：跳到具体的窗口、标签页和分屏
  - Terminal.app：跳到具体的窗口和标签页，最小化的窗口会自动还原
  - 其他终端：能看到会话和状态，但不能跳转
- **资源**：内存和 CPU 按整棵进程树统计（含 MCP 服务器、子 shell 等）。

## 状态

| 显示 | 含义 |
|---|---|
| ✗ 异常 | API 出错（需要装 hooks，见下文） |
| ● 待授权 | 等你批准工具调用 |
| ● 待确认 | 等你回答提问、关闭对话框等，原因写在下一行 |
| ○ 待输入 | 一轮已结束，等你下一条指令 |
| ◐ 执行中 | 正在思考或执行工具 |

需要你处理的排在最上面。"时长"是当前状态已持续的时间。

## 要求

- macOS，使用系统自带的 `/usr/bin/python3`，不需要装任何第三方包。
  新机器第一次运行时，如果弹窗提示安装"命令行开发者工具"，点安装即可（或者手动运行 `xcode-select --install`）
- 跳转到 Ghostty 需要 1.4 或更新（要用 AppleScript 里 terminal 的 `tty` 属性，1.3 还没有）；Terminal.app 没有版本要求

## 安装

### 方式一：一行命令（只要面板和跳转）

`aw` 只有一个文件，下载到 `~/.local/bin` 就能用：

```sh
mkdir -p ~/.local/bin && curl -fsSL https://raw.githubusercontent.com/FairyGuest/ai-cli-session-monitor/main/aw -o ~/.local/bin/aw && chmod +x ~/.local/bin/aw
```

### 方式二：git clone（方便更新，或者要装可选的 hooks）

```sh
git clone https://github.com/FairyGuest/ai-cli-session-monitor.git ~/ai-cli-session-monitor
mkdir -p ~/.local/bin && ln -sf ~/ai-cli-session-monitor/aw ~/.local/bin/aw
```

### 把 `~/.local/bin` 加进 PATH

运行 `which aw`，没有输出的话，说明 `~/.local/bin` 还不在 PATH 里（macOS 默认的 zsh）：

```sh
echo 'export PATH="$HOME/.local/bin:$PATH"' >> ~/.zshrc && source ~/.zshrc
```

### 验证

```sh
aw ls
```

能列出正在运行的 AI CLI 会话（Claude Code、Codex 等）就说明装好了。第一次跳转时，macOS 会询问是否允许控制 Ghostty 或 Terminal，选"好"。
如果之前点了拒绝，可以到"系统设置 → 隐私与安全性 → 自动化"里，给你运行 `aw` 的终端打开对应的开关。

### 更新

- 方式一：重新运行上面那行命令
- 方式二：`cd ~/ai-cli-session-monitor && git pull`

### 卸载

```sh
rm ~/.local/bin/aw                               # 两种方式都要
rm -rf ~/.cache/agentwatch                       # 状态缓存（装过 hooks 才有）
rm -rf ~/ai-cli-session-monitor                  # 方式二的仓库；装过 hooks 的话先运行 ./install.sh uninstall
```

## 用法

```sh
aw            # 全屏面板：↑↓ / j k / 滚轮 选择；回车、数字 1-9、鼠标单击 跳转；r 刷新；q 退出
aw window     # 新开一个 Ghostty 窗口专门跑面板（已开着就切过去；仅 Ghostty）
aw ls         # 打印一次列表
aw jump 2     # 跳到第 2 个会话；也可以写 tty，如 aw jump ttys003
```

建议开一个小窗口常驻 `aw`。在 Ghostty 里还可以用 `toggle_window_float_on_top` 让它浮在最上层。

## 可选：异常状态和系统通知

不装也能正常看状态和跳转。装了之后多两样：Claude Code 的 API 出错会标成"异常"；任务完成、等待授权、出错时弹出系统通知，点通知回到对应标签页。通知用 OSC 777 转义码，由终端自己弹出，目前只有 Ghostty 等少数终端支持，Terminal.app 不支持。

需要用方式二安装，在仓库目录里运行：

```sh
cd ~/ai-cli-session-monitor
./install.sh            # 往 ~/.claude/settings.json 加 hooks（会先备份），并关闭 Claude 自带的终端通知避免重复
./install.sh uninstall  # 移除
aw test                 # 在另一个标签页里运行，测试通知
```

只对之后新开的 Claude Code 会话生效。

## 已知限制

- 只有 Claude Code 会把"等授权"写进状态文件。Codex、Antigravity、Gemini、Qwen、OpenCode 的"待授权"都是推测的（回合进行中、没有子进程、CPU 接近 0）。
- 会话名优先用你给会话起的名字；没有的话用第一句有内容的提问。
- 读取的是各工具的内部文件格式（没有公开约定），它们升级后可能需要跟着改。
- Ghostty 的 AppleScript 官方仍标为预览功能。
- Terminal.app 一个窗口里有多个标签页时的跳转还没实测。

## License

MIT
