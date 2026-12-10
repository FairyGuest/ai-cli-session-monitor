#!/usr/bin/python3
"""aw (agent watch) —— 在 macOS 终端里监控多个 AI CLI 会话（Claude Code / Codex / Antigravity / Gemini / Qwen / OpenCode 等），一键跳转。
跳转支持 Ghostty（窗口/标签页/分屏）和 Terminal.app（窗口/标签页）。

不需要常驻服务：
  - 状态直接读各工具自己写的文件：Claude Code 的 ~/.claude/sessions/<pid>.json 和会话记录，
    Codex 的 ~/.codex/sessions 日志，Antigravity CLI (agy) 的 ~/.gemini/antigravity-cli 会话库，
    Gemini CLI / Qwen Code 的 chats/session-*.jsonl，OpenCode 的 opencode.db；
    其他工具（copilot、iflow、cursor-agent、droid、amp、aider、goose、crush）能自动发现、
    统计资源和跳转，状态只有粗略的 CPU 启发
  - `aw` 是全屏字符面板，可以放在一个 Ghostty 窗口里常驻
  - 可选：install.sh 把 `aw hook` 接到 Claude Code hooks 上，补充“异常”状态和系统通知
    （通知用 OSC 777 写到会话的 tty，由 Ghostty 弹出，点通知回到对应标签页）

用法：
  aw            字符面板（↑↓/jk/滚轮 选择，回车/数字/鼠标单击 跳转，q 退出）
  aw window     新开一个 Ghostty 窗口专门跑面板
  aw ls         打印一次列表
  aw jump N|TTY 跳到第 N 个会话或指定 tty（如 ttys003）
  aw hook       给 Claude Code hooks 用，从 stdin 读事件 JSON
  aw test       往当前终端发一条测试通知
"""
import json
import os
import re
import select
import shutil
import subprocess
import sys
import termios
import time
import tty as ttymod
import unicodedata

STATE_DIR = os.path.expanduser("~/.cache/agentwatch")
SELF = os.path.realpath(__file__)
AGENTS = {"claude": "claude", "claude.exe": "claude", "codex": "codex",
          "agy": "agy",  # Antigravity CLI
          "gemini": "gemini", "opencode": "opencode", "copilot": "copilot",
          "qwen": "qwen", "iflow": "iflow", "cursor-agent": "cursor",
          "droid": "droid", "amp": "amp", "aider": "aider",
          "goose": "goose", "crush": "crush"}
INTERP = ("node", "bun", "deno", "python")  # 这些解释器跑的 CLI，进程名看不出工具，要看命令行
STALE_SEC = 7 * 24 * 3600
REFRESH = 2.0

CLAUDE_SESSIONS = os.path.expanduser("~/.claude/sessions")
CLAUDE_PROJECTS = os.path.expanduser("~/.claude/projects")
CODEX_HOME = os.environ.get("CODEX_HOME", os.path.expanduser("~/.codex"))

# 状态 -> (符号, 显示文字, 颜色)。对应 Claude Code 的 busy / waiting / idle
STATES = {
    "error":      ("✗", "异常", "31;1"),
    "permission": ("●", "待授权", "35;1"),
    "confirm":    ("●", "待确认", "35;1"),
    "idle":       ("○", "待输入", "36"),
    "busy":       ("◐", "执行中", "33"),
    "unknown":    ("·", "未知", "90"),
}
ORDER = {k: i for i, k in enumerate(STATES)}
# Claude Code waitingFor 字段 -> 说明
WAIT_TEXT = {
    "permission prompt": "等待授权工具调用",
    "input needed": "等待回答提问",
    "dialog open": "有对话框未关闭",
    "sandbox request": "等待沙箱权限",
    "worker request": "子代理请求待处理",
    "goal proposal": "目标提议待确认",
}


def run(cmd, inp=None):
    try:
        return subprocess.run(cmd, input=inp, capture_output=True, text=True, timeout=5).stdout
    except Exception:
        return ""


# ---------- 进程扫描 ----------

def ps_table():
    rows = {}
    for line in run(["ps", "-axo", "pid=,ppid=,tty=,rss=,%cpu=,etime=,comm="]).splitlines():
        p = line.split(None, 6)
        if len(p) < 7:
            continue
        try:
            rows[int(p[0])] = dict(pid=int(p[0]), ppid=int(p[1]), tty=p[2], rss=int(p[3]),
                                   cpu=float(p[4]), etime=p[5], comm=os.path.basename(p[6]),
                                   args="")
        except ValueError:
            pass
    # comm 只有进程名；node/python 写的 CLI 还要命令行才认得出来
    for line in run(["ps", "-axo", "pid=,args="]).splitlines():
        p = line.split(None, 1)
        if len(p) == 2 and p[0].isdigit() and int(p[0]) in rows:
            rows[int(p[0])]["args"] = p[1][:300]
    return rows


def agent_of(r, claude_pids=()):
    """进程名大小写不固定（Claude 有时把进程标题设成 "Claude"），统一转小写；
    解释器进程（node/python 等）再看命令行第二个词（脚本路径）的 basename；
    另外 ~/.claude/sessions/<pid>.json 里登记过的进程一定是 Claude"""
    if not r:
        return None
    comm = r["comm"].lower()
    hit = AGENTS.get(comm)
    if not hit and comm.startswith(INTERP):
        for tok in (r.get("args") or "").split()[1:4]:
            if tok.startswith("-"):  # node --max-old-space-size=… script
                continue
            hit = AGENTS.get(os.path.basename(tok).lower())
            break
    return hit or ("claude" if r["pid"] in claude_pids else None)


def claude_registered():
    try:
        return {int(f[:-5]) for f in os.listdir(CLAUDE_SESSIONS) if f.endswith(".json") and f[:-5].isdigit()}
    except OSError:
        return set()


def find_agents(rows):
    reg = claude_registered()
    kids = {}
    for r in rows.values():
        kids.setdefault(r["ppid"], []).append(r["pid"])
    agents = []
    for r in rows.values():
        name = agent_of(r, reg)
        if not name or r["tty"] in ("??", "-"):
            continue
        if agent_of(rows.get(r["ppid"]), reg):  # 子进程算在父 agent 里
            continue
        # 把整棵子进程树（MCP、bash 等）的内存和 CPU 加起来
        rss, cpu, n, stack = 0, 0.0, 0, [r["pid"]]
        while stack:
            pid = stack.pop()
            c = rows.get(pid)
            if c:
                rss += c["rss"]
                cpu += c["cpu"]
                n += 1
                stack.extend(kids.get(pid, []))
        agents.append(dict(r, agent=name, tree_rss=rss, tree_cpu=cpu, tree_n=n,
                           nchild=len(kids.get(r["pid"], []))))
    return agents


def cwds(pids):
    if not pids:
        return {}
    out, cur, res = run(["lsof", "-a", "-p", ",".join(map(str, pids)), "-d", "cwd", "-Fn"]), None, {}
    for line in out.splitlines():
        if line.startswith("p"):
            cur = int(line[1:])
        elif line.startswith("n") and cur:
            res[cur] = line[1:]
    return res


def project_name(cwd):
    d = cwd
    while d and d != "/":
        if os.path.exists(os.path.join(d, ".git")):
            rel = os.path.relpath(cwd, d)
            return os.path.basename(d) + ("" if rel == "." else "/" + rel)
        d = os.path.dirname(d)
    return os.path.basename(cwd) or cwd


# ---------- 状态文件 ----------

def state_path(tty):
    return os.path.join(STATE_DIR, tty.replace("/dev/", "") + ".json")


def read_state(tty):
    try:
        with open(state_path(tty)) as f:
            return json.load(f)
    except Exception:
        return None


def collect():
    rows = ps_table()
    agents = find_agents(rows)
    dirs = cwds([a["pid"] for a in agents])
    agy = agy_locks([a["pid"] for a in agents if a["agent"] == "agy"])
    for a in agents:
        a["cwd"] = dirs.get(a["pid"], "?")
        a.update(name="", msg="", since=None, state="unknown")
        if a["agent"] == "claude":
            claude_info(a)
        elif a["agent"] == "codex":
            codex_info(a)
        elif a["agent"] == "agy":
            agy_info(a, agy.get(a["pid"]))
        elif a["agent"] in ("gemini", "qwen"):
            gemini_info(a)
        elif a["agent"] == "opencode":
            opencode_info(a)
        if a["state"] == "unknown" and a["tree_cpu"] >= 15:
            a["state"] = "busy"  # 没有状态文件可读的工具：CPU 高就当执行中
        a["project"] = project_name(a["cwd"])
    agents.sort(key=lambda a: (ORDER.get(a["state"], 9), a["tty"]))
    return agents


def read_json(path):
    try:
        with open(path) as f:
            return json.load(f)
    except Exception:
        return None


def claude_info(a):
    """真实状态来自 Claude Code 自己维护的 ~/.claude/sessions/<pid>.json；
    hook 写的状态文件只补充细节（最近的提问/回复、授权内容、API 异常）。"""
    s = read_json(os.path.join(CLAUDE_SESSIONS, "%d.json" % a["pid"])) or {}
    h = read_state(a["tty"])
    if h and h.get("pid") != a["pid"]:
        h = None
    h = h or {}
    if s.get("cwd"):
        a["cwd"] = s["cwd"]
    a["name"] = s.get("name", "")
    tr = transcript(s.get("sessionId"), a["cwd"])
    if s.get("nameSource") != "user":  # 自动生成的名字（如 claude-d7）没意义，用第一句有内容的提问
        a["name"] = (first_prompt(tr) if tr else "") or "（新会话，尚未提问）"
    last_prompt, last_reply, cur = tail_info(tr)
    if cur:
        a["cwd"] = cur
    status, wf = s.get("status"), s.get("waitingFor")
    if status:
        a["since"] = (s.get("statusUpdatedAt") or s.get("updatedAt") or 0) / 1000 or None
        if status == "busy":
            a["state"] = "busy"
            a["msg"] = (h.get("msg") if h.get("state") == "running" else "") or last_prompt
        elif status == "waiting":
            a["state"] = "permission" if wf == "permission prompt" else "confirm"
            a["msg"] = (h.get("msg") if h.get("state") == "waiting" else "") or WAIT_TEXT.get(wf, wf or "")
        else:
            a["state"] = "idle"
            a["msg"] = (h.get("msg") if h.get("state") == "done" else "") or last_reply
        # API 异常只有 hook 知道；之后没有新的状态变化就一直显示异常
        if h.get("state") == "error" and status != "busy" and h.get("ts", 0) >= (a["since"] or 0) - 2:
            a.update(state="error", msg=h.get("msg", ""), since=h["ts"])
    elif h:  # 旧版 Claude 没有 sessions 文件，只能靠 hook
        a["state"] = {"running": "busy", "waiting": "permission", "done": "idle",
                      "idle": "idle", "error": "error"}.get(h.get("state"), "unknown")
        a["msg"], a["since"] = h.get("msg", ""), h.get("ts")


_FIRST = {}


def transcript(sid, cwd):
    if not sid:
        return None
    p = os.path.join(CLAUDE_PROJECTS, re.sub(r"[^A-Za-z0-9]", "-", cwd), sid + ".jsonl")
    if os.path.exists(p):
        return p
    import glob
    hits = glob.glob(os.path.join(CLAUDE_PROJECTS, "*", sid + ".jsonl"))
    return hits[0] if hits else None


def prompt_text(ev):
    c = (ev.get("message") or {}).get("content")
    if isinstance(c, list):
        c = " ".join(x.get("text", "") for x in c if isinstance(x, dict) and x.get("type") == "text")
    c = (c or "").strip()
    if not c or c.startswith("<") or c.startswith("Caveat:") or ev.get("isMeta"):
        return ""
    return c.strip("“”\"' ")


TRIVIAL = {"resume", "continue", "继续", "hi", "hello", "你好", "ok", "好", "好的", "y", "yes", "n", "no"}


def trivial(t):
    """没有信息量的开场：resume/继续/很短的回复/斜杠命令/系统插入的提示"""
    t = t.strip().lower()
    return (t in TRIVIAL or width(t) < 6 or t.startswith("/")
            or t.startswith("your response above was stopped") or t.startswith("[request interrupted"))


def first_prompt(path):
    """会话里第一句有内容的提问。按行增量扫描：记住读到哪里，找到后不再读。"""
    off, text = _FIRST.get(path, (0, ""))
    if text:
        return text
    try:
        with open(path, "rb") as f:
            f.seek(off)
            for raw in f:
                if not raw.endswith(b"\n"):  # 最后一行还没写完，下次再读
                    break
                off += len(raw)
                if b'"type":"user"' not in raw:
                    continue
                try:
                    t = prompt_text(json.loads(raw))
                except Exception:
                    continue
                if t and not trivial(t):
                    text = t
                    break
    except OSError:
        pass
    _FIRST[path] = (off, text)
    return text


def tail_info(path):
    """(最近一次提问, 最近一次回复文字, 当前工作目录)，只读文件末尾。
    Claude 在会话里 cd 过的话，进程目录不变，真正的工作目录记在每条消息的 cwd 字段里"""
    if not path:
        return "", "", ""
    prompt = reply = cwd = ""
    try:
        with open(path, "rb") as f:
            f.seek(0, 2)
            f.seek(max(0, f.tell() - 150000))
            lines = f.read().decode("utf-8", "ignore").splitlines()[1:]
    except OSError:
        return "", "", ""
    for raw in reversed(lines):
        if '"cwd":"' in raw:
            try:
                cwd = json.loads(raw).get("cwd", "")
            except Exception:
                continue
            if cwd:
                break
    for raw in lines:
        if '"last-prompt"' in raw or '"type":"assistant"' in raw:
            try:
                ev = json.loads(raw)
            except Exception:
                continue
            if ev.get("type") == "last-prompt":
                prompt = ev.get("lastPrompt", "") or prompt
            elif ev.get("type") == "assistant":
                c = (ev.get("message") or {}).get("content") or []
                t = " ".join(x.get("text", "") for x in c if isinstance(x, dict) and x.get("type") == "text")
                reply = t.strip() or reply
    return prompt.strip("“”\"' "), reply, cwd


def iso_ts(s):
    try:
        from datetime import datetime
        return datetime.fromisoformat(s.replace("Z", "+00:00")).timestamp()
    except Exception:
        return None


def codex_rollout(a):
    out = run(["lsof", "-p", str(a["pid"]), "-Fn"])
    for line in out.splitlines():
        if line.startswith("n") and "/rollout-" in line and line.endswith(".jsonl"):
            return line[1:]
    # 没拿着文件句柄时：找最近修改、cwd 相同的 rollout
    best = None
    root = os.path.join(CODEX_HOME, "sessions")
    for d, _, files in os.walk(root):
        for fn in files:
            if fn.startswith("rollout-") and fn.endswith(".jsonl"):
                p = os.path.join(d, fn)
                m = os.path.getmtime(p)
                if time.time() - m < 2 * 86400 and (not best or m > best[0]):
                    try:
                        with open(p) as f:
                            meta = json.loads(f.readline()).get("payload", {})
                    except Exception:
                        continue
                    if meta.get("cwd") == a["cwd"]:
                        best = (m, p)
    return best[1] if best else None


def codex_name(sid):
    try:
        with open(os.path.join(CODEX_HOME, "session_index.jsonl"), "rb") as f:
            f.seek(0, 2)
            f.seek(max(0, f.tell() - 200000))
            name = ""
            for line in f.read().decode("utf-8", "ignore").splitlines():
                if sid in line:
                    try:
                        name = json.loads(line).get("thread_name", "") or name
                    except Exception:
                        pass
            return name
    except OSError:
        return ""


def codex_info(a):
    """Codex 状态来自它的 rollout 日志：task_started/task_complete 等事件。
    授权请求不写日志，用“有未返回的工具调用 + 没有子进程在跑”推测。"""
    p = codex_rollout(a)
    if not p:
        return
    try:
        with open(p, "rb") as f:
            f.seek(0, 2)
            f.seek(max(0, f.tell() - 300000))
            lines = f.read().decode("utf-8", "ignore").splitlines()
    except OSError:
        return
    state, since, msg, pending = "idle", None, "", set()
    for line in lines:
        try:
            ev = json.loads(line)
        except Exception:
            continue
        typ, pl = ev.get("type"), ev.get("payload") or {}
        pt = pl.get("type", "")
        ts = iso_ts(ev.get("timestamp", ""))
        if typ == "session_meta" and pl.get("cwd"):
            a["cwd"] = pl["cwd"]
        if typ == "event_msg":
            if pt == "task_started":
                state, since, pending = "busy", ts, set()
            elif pt in ("task_complete", "turn_aborted"):
                state, since, pending = "idle", ts, set()
                msg = pl.get("last_agent_message") or msg
            elif pt in ("error", "stream_error"):
                state, since, msg = "error", ts, pl.get("message", "")
            elif pt == "user_message":
                msg = pl.get("message", "") or msg
            elif pt.endswith("approval_request") or pt == "request_user_input":
                state, since = "permission", ts
        elif typ == "response_item":
            if pt in ("function_call", "custom_tool_call", "local_shell_call") and pl.get("call_id"):
                pending.add(pl["call_id"])
            elif pt.endswith("_output") and pl.get("call_id"):
                pending.discard(pl["call_id"])
                if state == "permission":
                    state = "busy"
    if state == "busy" and pending and a["nchild"] == 0 and a["tree_cpu"] < 3:
        state = "permission"
    a["state"], a["since"], a["msg"] = state, since or os.path.getmtime(p), msg
    m = re.search(r"([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\.jsonl$", p)
    if m:
        a["name"] = codex_name(m.group(1))


# ---------- Antigravity CLI (agy) ----------

AGY_HOME = os.path.expanduser("~/.gemini/antigravity-cli")


def agy_locks(pids):
    """agy 进程一直握着 presence/<会话号>.lock，用它把 pid 对应到会话"""
    res, cur = {}, None
    if not pids:
        return res
    for line in run(["lsof", "-p", ",".join(map(str, pids)), "-Fpn"]).splitlines():
        if line.startswith("p"):
            cur = int(line[1:])
        elif line.startswith("n") and "/presence/" in line and line.endswith(".lock"):
            res[cur] = os.path.basename(line[1:])[:-5]
    return res


def agy_history(conv):
    """从 history.jsonl 末尾找这个会话的提问：(第一句, 最近一句, 最近时间, 工作目录)"""
    first = last = ws = ""
    ts = None
    try:
        with open(os.path.join(AGY_HOME, "history.jsonl"), "rb") as f:
            f.seek(0, 2)
            f.seek(max(0, f.tell() - 200000))
            for line in f.read().decode("utf-8", "ignore").splitlines():
                if conv not in line:
                    continue
                try:
                    ev = json.loads(line)
                except Exception:
                    continue
                if ev.get("conversationId") != conv:
                    continue
                ws = ev.get("workspace") or ws
                d = (ev.get("display") or "").strip()
                if ev.get("type") == "slash_command" or trivial(d):
                    continue
                first = first or d
                last, ts = d, (ev.get("timestamp") or 0) / 1000 or None
    except OSError:
        pass
    return first, last, ts, ws


_AGY_DB = {}


def agy_steps(conv):
    """会话库里最后一步：(status, 等授权的命令, 最后写盘时间)。
    库是 WAL 模式，agy 开着时直接只读打开会失败，所以把 db 和 -wal 拷到
    缓存目录再读；按 mtime 缓存，文件没变就不重拷。"""
    src = os.path.join(AGY_HOME, "conversations", conv + ".db")
    wal = src + "-wal"
    try:
        mt = os.path.getmtime(src)
        mtw = os.path.getmtime(wal) if os.path.exists(wal) else 0
    except OSError:
        return None, "", None
    stamp, wrote = (mt, mtw), max(mt, mtw)
    hit = _AGY_DB.get(conv)
    if hit and hit[0] == stamp:
        return hit[1]
    res = (None, "", wrote)
    try:
        if os.path.getsize(src) > 64 * 1024 * 1024:
            raise ValueError("db too big")
        import sqlite3
        tmp = os.path.join(STATE_DIR, "agy")
        os.makedirs(tmp, exist_ok=True)
        dst = os.path.join(tmp, conv + ".db")
        shutil.copyfile(src, dst)
        if mtw:
            shutil.copyfile(wal, dst + "-wal")
        elif os.path.exists(dst + "-wal"):
            os.remove(dst + "-wal")
        c = sqlite3.connect(dst)
        row = c.execute("select step_type, status, step_payload "
                        "from steps order by idx desc limit 1").fetchone()
        c.close()
        cmd = ""
        if row and row[0] == 132 and row[1] == 9 and row[2]:
            # 等授权时最后一步就是这个工具调用，protobuf 里能看到命令 JSON
            m = re.search(rb'"CommandLine":"((?:[^"\\]|\\.)*)"', row[2])
            if m:
                try:
                    cmd = json.loads('"%s"' % m.group(1).decode("utf-8", "ignore"))
                except Exception:
                    cmd = ""
        res = (row[1] if row else None, cmd, wrote)
        _AGY_DB[conv] = (stamp, res)
    except Exception:
        if hit:
            return hit[1]
    return res


def agy_info(a, conv):
    """Antigravity CLI：最后一步状态 2/8/9 = 回合进行中，其余 = 待输入
    （实测 3 = 完成，6/7 = 取消或跳过）。等授权不落盘，只能推测：
    回合进行中 + 没有子进程 + CPU 低 + 十几秒没写盘。"""
    if not conv:
        return
    first, last, ts, ws = agy_history(conv)
    meta = read_json(os.path.join(AGY_HOME, "cache", "conversation_metadata.json")) or {}
    s = ((meta.get("conversations") or {}).get(conv) or {}).get("summary") or {}
    if ws:
        a["cwd"] = ws
    a["name"] = s.get("Title") or first or (s.get("Preview") or "").strip() or "（新会话，尚未提问）"
    st, cmd, wrote = agy_steps(conv)
    if st in (2, 8, 9):
        a.update(state="busy", msg=last, since=ts or wrote)
        if (st == 9 and a["nchild"] == 0 and a["tree_cpu"] < 5
                and wrote and time.time() - wrote > 15):
            a.update(state="permission", since=wrote,
                     msg="等待授权（推测）" + ("：" + cmd if cmd else ""))
    elif st is not None:
        a.update(state="idle", msg=last, since=wrote)


# ---------- Gemini CLI / Qwen Code ----------

GEM_HOME = os.environ.get("GEMINI_CLI_HOME", os.path.expanduser("~/.gemini"))
QWEN_HOME = os.environ.get("QWEN_HOME", os.path.expanduser("~/.qwen"))
# 工具调用落盘的 status 里算"这轮还没完"的几种
GEM_PENDING = ("scheduled", "executing", "awaiting_approval", "validating")


def gemini_chats_dir(a):
    """会话目录：gemini 用 ~/.gemini/projects.json 的 路径->slug 映射到 tmp/<slug>/chats；
    qwen（gemini 分支）在 ~/.qwen/projects/<路径转连字符>/chats"""
    cwd = os.path.realpath(a["cwd"])
    if a["agent"] == "qwen":
        return os.path.join(QWEN_HOME, "projects", re.sub(r"[^A-Za-z0-9]", "-", cwd), "chats")
    m = (read_json(os.path.join(GEM_HOME, "projects.json")) or {}).get("projects") or {}
    slug = m.get(cwd) or m.get(a["cwd"])
    if not slug:  # 兜底：挨个比对 .project_root
        try:
            for d in os.listdir(os.path.join(GEM_HOME, "tmp")):
                p = os.path.join(GEM_HOME, "tmp", d, ".project_root")
                try:
                    if open(p).read().strip() in (cwd, a["cwd"]):
                        slug = d
                        break
                except OSError:
                    continue
        except OSError:
            pass
    return os.path.join(GEM_HOME, "tmp", slug, "chats") if slug else None


def gemini_info(a):
    """Gemini CLI（qwen 同构）：会话是 chats/session-*.jsonl，逐条增量落盘。
    最后一条是 user，或最后一条 gemini 带未完成的工具调用 -> 这轮还在跑；
    等授权和执行中在盘上都是 scheduled，区分靠进程启发式（同 codex）。"""
    d = gemini_chats_dir(a)
    if not d:
        return
    import glob
    files = [f for f in glob.glob(os.path.join(d, "*.jsonl"))
             if time.time() - os.path.getmtime(f) < STALE_SEC]
    if not files:
        return
    p = max(files, key=os.path.getmtime)
    try:
        with open(p, "rb") as f:
            head = f.readline()
            f.seek(0, 2)
            f.seek(max(len(head), f.tell() - 150000))
            lines = f.read().decode("utf-8", "ignore").splitlines()
    except OSError:
        return
    first = last_user = last_reply = ""
    last_type, pending, since = "", [], None
    for raw in [head.decode("utf-8", "ignore")] + lines:
        try:
            ev = json.loads(raw)
        except Exception:
            continue
        if ev.get("$set"):
            since = iso_ts(ev["$set"].get("lastUpdated", "")) or since
            continue
        t = ev.get("type")
        if t == "user":
            c = ev.get("content")
            if isinstance(c, list):
                c = " ".join(x.get("text", "") for x in c if isinstance(x, dict))
            c = (c or "").strip()
            if c and not c.startswith("<") and not trivial(c):
                first = first or c
                last_user = c
        elif t == "gemini":
            last_reply = (ev.get("content") or "").strip() or last_reply
            pending = [tc for tc in (ev.get("toolCalls") or [])
                       if tc.get("status") in GEM_PENDING]
        if t in ("user", "gemini"):
            last_type = t
            since = iso_ts(ev.get("timestamp", "")) or since
    a["name"] = first or "（新会话，尚未提问）"
    a["since"] = since or os.path.getmtime(p)
    if last_type == "user" or pending:
        a.update(state="busy", msg=last_user)
        if (pending and a["tree_n"] <= 2 and a["tree_cpu"] < 5
                and time.time() - os.path.getmtime(p) > 15):
            names = ", ".join(tc.get("displayName") or tc.get("name", "?") for tc in pending[:3])
            a.update(state="permission", msg="等待授权（推测）：" + names,
                     since=os.path.getmtime(p))
    elif last_type == "gemini":
        a.update(state="idle", msg=last_reply or last_user)


# ---------- OpenCode ----------

OC_DB = os.path.join(os.environ.get("XDG_DATA_HOME", os.path.expanduser("~/.local/share")),
                     "opencode", "opencode.db")
_OC_CACHE = {}


def oc_db():
    """全局一个 SQLite（WAL），复用 agy 的拷贝套路；返回缓存目录里的副本路径"""
    wal = OC_DB + "-wal"
    try:
        mt = os.path.getmtime(OC_DB)
        mtw = os.path.getmtime(wal) if os.path.exists(wal) else 0
    except OSError:
        return None
    stamp = (mt, mtw)
    dst = os.path.join(STATE_DIR, "opencode.db")
    if _OC_CACHE.get("stamp") == stamp and os.path.exists(dst):
        return dst
    try:
        os.makedirs(STATE_DIR, exist_ok=True)
        shutil.copyfile(OC_DB, dst)
        if mtw:
            shutil.copyfile(wal, dst + "-wal")
        elif os.path.exists(dst + "-wal"):
            os.remove(dst + "-wal")
        _OC_CACHE["stamp"] = stamp
        return dst
    except OSError:
        return dst if os.path.exists(dst) else None


def opencode_info(a):
    """OpenCode（1.19 实测的库结构）：session 表有 directory/title/time_updated，
    message.data 是 JSON（role、time.completed 等，回合行为未实测——没有可用的
    模型账号，跑不了真实回合）。最后一条是用户消息、或助手消息还没写 completed
    就当执行中；等授权同样不落盘，用进程启发式推测。"""
    p = oc_db()
    if not p:
        return
    import sqlite3
    try:
        c = sqlite3.connect(p)
        cwd = os.path.realpath(a["cwd"])
        row = c.execute("select id, title, time_updated from session "
                        "where directory in (?, ?) and parent_id is null "
                        "order by time_updated desc limit 1", (cwd, a["cwd"])).fetchone()
        if not row:
            row = c.execute(
                "select s.id, s.title, s.time_updated from session s "
                "join project p on p.id = s.project_id "
                "where p.worktree in (?, ?) and s.parent_id is null "
                "order by s.time_updated desc limit 1", (cwd, a["cwd"])).fetchone()
        if not row:
            c.close()
            return
        sid, title, upd = row
        m = c.execute("select data from message where session_id = ? "
                      "order by time_created desc limit 1", (sid,)).fetchone()
        c.close()
    except Exception:
        return
    a["name"] = (title or "").strip() or "（新会话，尚未提问）"
    a["since"] = (upd or 0) / 1000 or None
    role, done = "", True
    try:
        d = json.loads(m[0]) if m and m[0] else {}
        role = d.get("role", "")
        done = bool((d.get("time") or {}).get("completed"))
    except Exception:
        pass
    if role == "user" or (role == "assistant" and not done):
        a.update(state="busy", msg="")
        if (a["tree_n"] <= 2 and a["tree_cpu"] < 5
                and a["since"] and time.time() - a["since"] > 15):
            a.update(state="permission", msg="等待授权工具调用（推测）")
    elif role:
        a["state"] = "idle"


# ---------- 展示 ----------

def cw(ch):
    if unicodedata.combining(ch):
        return 0
    return 2 if unicodedata.east_asian_width(ch) in "WF" else 1


def width(s):
    return sum(cw(ch) for ch in s)


def pad(s, n, align="<"):
    """按显示宽度截断/补齐（中文算 2 格），超长时末尾放 …"""
    s = "".join(ch for ch in s if ch >= " ")
    if width(s) > n:
        out, w = "", 0
        for ch in s:
            if w + cw(ch) > n - 1:
                break
            out, w = out + ch, w + cw(ch)
        s = out + "…"
    gap = " " * (n - width(s))
    return gap + s if align == ">" else s + gap


def ago(ts):
    """当前状态已持续的时长：不到 1 小时 mm:ss，不到 1 天 XhYYm，再长 Xd"""
    if not ts:
        return ""
    t = max(0, int(time.time() - ts))
    if t < 3600:
        return "%02d:%02d" % (t // 60, t % 60)
    if t < 86400:
        return "%dh%02dm" % (t // 3600, t % 3600 // 60)
    return "%dd" % (t // 86400)


def ansi(segs, color=True, base=""):
    """segs: [(文字, 样式)]，样式是 SGR 参数如 '33'；base 叠加在每段上（选中行用 '7' 反色）"""
    if not color:
        return "".join(t for t, _ in segs)
    out = ""
    for t, st in segs:
        codes = ";".join(c for c in ("0", base, st) if c)
        out += "\033[%sm%s" % (codes, t)
    return out + "\033[0m"


FIXED = [("工具", 7, "<"), ("状态", 8, "<"), ("时长", 6, ">"), ("内存", 6, ">"), ("CPU", 5, ">")]


def table(agents, W):
    """返回 [(segs, tty)]，每行恰好 W 宽。tty 用来把鼠标点击映射到会话。"""
    show_tty = W >= 84
    fixed = 4 + sum(w + 1 for _, w, _ in FIXED) + (9 if show_tty else 0)
    P = max(16, W - fixed - 2)          # 会话 + 目录 两列共用的宽度
    D = min(20, max(8, P * 2 // 5))     # 目录
    N = P - D                           # 会话
    hdr = " #  " + pad("会话", N) + " " + pad("目录", D) + " " + " ".join(pad(n, w, a) for n, w, a in FIXED)
    hdr += (" " + pad("TTY", 8)) if show_tty else ""
    out = [([(pad(hdr, W), "1")], None)]
    if not agents:
        out.append(([(pad("  未发现正在运行的 AI CLI 会话", W), "90")], None))
    for i, a in enumerate(agents, 1):
        sym, label, c = STATES.get(a["state"], ("?", a["state"], ""))
        segs = [(pad(" %d" % i if i <= 9 else "  ", 4), "90"),
                (pad(a["name"] or "—", N) + " ", "1"),
                (pad(a["project"], D) + " ", ""),
                (pad(a["agent"], 7) + " ", ""),
                (pad(sym + " " + label, 8) + " ", c),
                (pad(ago(a["since"]), 6, ">") + " ", "90"),
                (pad("%dM" % (a["tree_rss"] // 1024), 6, ">") + " ", ""),
                (pad("%.0f%%" % a["tree_cpu"], 5, ">"), "")]
        if show_tty:
            segs.append((" " + pad(a["tty"], 8), "90"))
        used = sum(width(t) for t, _ in segs)
        segs.append((" " * max(0, W - used), ""))
        out.append((segs, a["tty"]))
        if a.get("msg"):
            m = " ".join(a["msg"].split())
            out.append(([("    └ ", "90"), (pad(m, W - 6), "90")], a["tty"]))
    return out


def summary(agents):
    cnt = {}
    for a in agents:
        cnt[a["state"]] = cnt.get(a["state"], 0) + 1
    segs = [(" 会话 %d" % len(agents), "1")]
    for k, (sym, label, c) in STATES.items():
        if cnt.get(k):
            segs += [("  ·  ", "90"), ("%s %s %d" % (sym, label, cnt[k]), c)]
    return segs


def render(agents, color=True):
    W = min(shutil.get_terminal_size((100, 24)).columns, 120) if color else 100
    lines = [ansi(summary(agents), color), ""]
    lines += [ansi(segs, color).rstrip() for segs, _ in table(agents, W)]
    return "\n".join(lines)


# ---------- 跳转 ----------

JUMP_SCRIPTS = {
    "Ghostty": '''
on run argv
  set target to item 1 of argv
  tell application "Ghostty"
    repeat with term in terminals
      if tty of term is target then
        focus term
        activate
        return "ok"
      end if
    end repeat
  end tell
  return "notfound"
end run''',
    "Terminal": '''
on run argv
  set target to item 1 of argv
  tell application "Terminal"
    repeat with w in windows
      try
        repeat with t in tabs of w
          if tty of t is target then
            -- w 是按序号引用的，窗口顺序一变就指向别的窗口，所以先换成 id 引用
            set win to window id (id of w)
            if miniaturized of win then
              -- 还原动画结束前设置 index 不生效
              set miniaturized of win to false
              activate
              delay 0.6
            end if
            set selected of t to true
            set index of win to 1
            activate
            return "ok"
          end if
        end repeat
      end try
    end repeat
  end tell
  return "notfound"
end run''',
}
# 进程名（小写）-> 终端
TERMINAL_PROCS = {"ghostty": "Ghostty", "terminal": "Terminal"}


def terminal_of(tty):
    """沿 tty 上进程的父链往上找，看是哪个终端开的"""
    rows = ps_table()
    for r in rows.values():
        if r["tty"] != tty:
            continue
        pid = r["pid"]
        for _ in range(30):
            c = rows.get(pid)
            if not c:
                break
            app = TERMINAL_PROCS.get(c["comm"].lower())
            if app:
                return app
            pid = c["ppid"]
    return None


def jump(tty):
    tty = tty.replace("/dev/", "")
    app = terminal_of(tty)
    if app not in JUMP_SCRIPTS:
        sys.stderr.write("%s 不在 Ghostty 或 Terminal 里，无法跳转\n" % tty)
        return False
    out = subprocess.run(["osascript", "-", "/dev/" + tty], input=JUMP_SCRIPTS[app],
                         capture_output=True, text=True)
    if out.stdout.strip() != "ok":
        sys.stderr.write("在 %s 里没找到 %s（%s）\n" % (app, tty, (out.stderr or out.stdout).strip()))
        return False
    return True


# ---------- 提醒 ----------

def notify(tty, title, body):
    """Ghostty 桌面通知：OSC 777 写到会话的 tty。点通知 Ghostty 会切到这个终端。"""
    clean = lambda s: s.replace(";", "，").replace("\x07", "").replace("\x1b", "").replace("\n", " ")[:180]
    try:
        with open("/dev/" + tty, "w") as f:
            f.write("\033]777;notify;%s;%s\a" % (clean(title), clean(body)))
    except OSError:
        pass


def my_tty():
    """沿父进程往上找第一个有 tty 的，返回 (tty, agent_pid)。"""
    rows = ps_table()
    pid, agent_pid, t = os.getpid(), None, None
    for _ in range(30):
        r = rows.get(pid)
        if not r:
            break
        if agent_of(r) and agent_pid is None:
            agent_pid = pid
        if r["tty"] not in ("??", "-") and t is None:
            t = r["tty"]
        if t and agent_pid:
            break
        pid = r["ppid"]
    return t, agent_pid


def hook():
    try:
        ev = json.load(sys.stdin)
    except Exception:
        return
    name = ev.get("hook_event_name", "")
    t, apid = my_tty()
    if not t:
        return
    os.makedirs(STATE_DIR, exist_ok=True)
    path = state_path(t)
    if name == "SessionEnd":
        try:
            os.remove(path)
        except OSError:
            pass
        return
    prev = read_state(t) or {}
    cwd = ev.get("cwd") or prev.get("cwd", "")
    proj = project_name(cwd) if cwd else t
    state, msg, alert = None, "", None

    if name == "SessionStart":
        state = "idle"
    elif name == "UserPromptSubmit":
        state, msg = "running", ev.get("prompt", "")
    elif name in ("PostToolUse", "PreToolUse"):
        if prev.get("state") == "running" and prev.get("pid") == apid:
            return  # 已经是运行中，不用重写
        state, msg = "running", prev.get("msg", "") if prev.get("state") == "running" else ""
    elif name == "Notification":
        ntype = ev.get("notification_type", "")
        if ntype in ("idle_prompt", "auth_success"):
            return
        state, msg = "waiting", ev.get("message", "需要你确认")
        alert = ("⏸ %s 等你输入" % proj, msg)
    elif name == "Stop":
        state, msg = "done", ev.get("last_assistant_message", "") or ""
        alert = ("✅ %s 完成" % proj, " ".join(msg.split())[:120] or "任务完成")
    elif name == "StopFailure":
        err = ev.get("error") or ev.get("error_type") or ev.get("message") or "API 出错"
        state, msg = "error", str(err)
        alert = ("❌ %s 出错" % proj, str(err))
    if not state:
        return

    data = dict(state=state, msg=msg[:300], ts=time.time(), pid=apid, cwd=cwd,
                session_id=ev.get("session_id"), agent="claude")
    tmp = path + ".tmp"
    with open(tmp, "w") as f:
        json.dump(data, f, ensure_ascii=False)
    os.replace(tmp, path)
    if alert:
        notify(t, *alert)


def cleanup():
    if not os.path.isdir(STATE_DIR):
        return
    live = {a["tty"]: a["pid"] for a in find_agents(ps_table())}
    for fn in os.listdir(STATE_DIR):
        p = os.path.join(STATE_DIR, fn)
        st = read_state(fn[:-5]) if fn.endswith(".json") else None
        if not st or live.get(fn[:-5]) != st.get("pid") or time.time() - os.path.getmtime(p) > STALE_SEC:
            try:
                os.remove(p)
            except OSError:
                pass


# ---------- 面板 ----------

TITLE = "aw · AI 会话监控"
BORDER = "90"


def boxed(segs, inner, base=""):
    w = sum(width(t) for t, _ in segs)
    if w < inner:
        segs = segs + [(" " * (inner - w), "")]
    elif w > inner:
        segs = [(pad("".join(t for t, _ in segs), inner), "")]
    return "\033[0;%sm│" % BORDER + ansi(segs, base=base) + "\033[0;%sm│\033[0m" % BORDER


def frame(agents, sel, W, H, note):
    """画整屏，返回 (文本, 每一行对应的 tty)"""
    inner = W - 2
    clock = time.strftime(" %H:%M:%S ")
    title = " %s " % TITLE
    fill = max(0, W - 4 - width(title) - width(clock))
    lines = [(ansi([("╭─", BORDER), (title, "1"), ("─" * fill, BORDER), (clock, "90"), ("─╮", BORDER)]), None),
             (boxed(summary(agents), inner), None),
             (ansi([("├" + "─" * inner + "┤", BORDER)]), None)]
    body = H - 4
    for segs, t in table(agents, inner)[:body]:
        lines.append((boxed(segs, inner, "7" if t and t == sel else ""), t))
    while len(lines) < H - 1:
        lines.append((boxed([], inner), None))
    hint = " ↑↓ 选择 · 回车/数字/单击 跳转 · q 退出 "
    tail = (" %s " % note) if note else ""
    fill = max(0, W - 4 - width(hint) - width(tail))
    lines.append((ansi([("╰─", BORDER), (hint, "90"), ("─" * fill, BORDER), (tail, "36"), ("─╯", BORDER)]), None))
    return "\033[H" + "\r\n".join(l for l, _ in lines), [t for _, t in lines]


TOKENS = re.compile(r"\x1b\[<(\d+);(\d+);(\d+)([Mm])|\x1b(?:\[|O)([ABCD])|(\x1b)|(.)", re.S)


def panel():
    fd = sys.stdin.fileno()
    old = termios.tcgetattr(fd)
    agents, sel, note, last, last_clean, rowmap = [], None, "", 0.0, 0.0, []

    def go(a):
        nonlocal note, sel
        sel = a["tty"]
        note = ("→ %s" % a["project"]) if jump(a["tty"]) else "跳转失败"

    try:
        ttymod.setcbreak(fd)
        # 备用屏幕、隐藏光标、开鼠标（SGR 模式）、设窗口标题
        sys.stdout.write("\033[?1049h\033[?25l\033[?1000h\033[?1006h\033]2;%s\007" % TITLE)
        while True:
            now = time.time()
            if now - last_clean > 60:
                cleanup()
                last_clean = now
            if now - last >= REFRESH:
                agents, last = collect(), now
            ttys = [a["tty"] for a in agents]
            if sel not in ttys:
                sel = ttys[0] if ttys else None
            size = shutil.get_terminal_size((80, 24))
            W, H = max(40, size.columns), max(8, size.lines)
            text, rowmap = frame(agents, sel, W, H, note)
            sys.stdout.write(text)
            sys.stdout.flush()

            r, _, _ = select.select([fd], [], [], 0.5)
            if not r:
                continue
            data = os.read(fd, 1024).decode("utf-8", "ignore")
            for m in TOKENS.finditer(data):
                b, x, y, press, arrow, esc, ch = m.groups()
                move = 0
                if b is not None:
                    b, y = int(b), int(y)
                    if press == "M" and b == 0 and 1 <= y <= len(rowmap) and rowmap[y - 1]:
                        go(next(a for a in agents if a["tty"] == rowmap[y - 1]))
                    elif b in (64, 65):
                        move = -1 if b == 64 else 1
                elif arrow in ("A", "B"):
                    move = -1 if arrow == "A" else 1
                elif ch in ("k", "j"):
                    move = -1 if ch == "k" else 1
                elif ch in ("\r", "\n", " ") and sel:
                    go(next(a for a in agents if a["tty"] == sel))
                elif ch and ch.isdigit() and 1 <= int(ch) <= len(agents):
                    go(agents[int(ch) - 1])
                elif ch == "r":
                    last = 0.0
                elif ch == "q":
                    return
                if move and ttys:
                    i = ttys.index(sel) if sel in ttys else 0
                    sel = ttys[max(0, min(len(ttys) - 1, i + move))]
    except KeyboardInterrupt:
        pass
    finally:
        sys.stdout.write("\033[?1006l\033[?1000l\033[?25h\033[?1049l")
        sys.stdout.flush()
        termios.tcsetattr(fd, termios.TCSADRAIN, old)


def open_window():
    """已有面板窗口就切过去，没有就新开一个 Ghostty 窗口跑面板。"""
    script = '''
on run argv
  set cmd to item 1 of argv
  set ttl to item 2 of argv
  tell application "Ghostty"
    repeat with term in terminals
      if name of term is ttl then
        focus term
        activate
        return "focused"
      end if
    end repeat
    set cfg to new surface configuration
    set command of cfg to cmd
    new window with configuration cfg
    activate
  end tell
  return "opened"
end run'''
    out = subprocess.run(["osascript", "-", SELF, TITLE], input=script, capture_output=True, text=True)
    print(out.stdout.strip() or out.stderr.strip())


def main():
    args = sys.argv[1:]
    cmd = args[0] if args else ""
    if cmd == "hook":
        try:
            hook()
        except Exception:
            pass  # hook 永远不能打断 Claude
    elif cmd == "ls":
        print(render(collect(), color=sys.stdout.isatty()))
    elif cmd == "jump" and len(args) > 1:
        target = args[1]
        if target.isdigit():
            agents = collect()
            i = int(target)
            if not 1 <= i <= len(agents):
                sys.exit("没有第 %d 个会话" % i)
            target = agents[i - 1]["tty"]
        sys.exit(0 if jump(target) else 1)
    elif cmd == "window":
        open_window()
    elif cmd == "test":
        t, _ = my_tty()
        notify(t, "aw 测试", "点这条通知应该回到 %s" % t)
        print("已向 %s 发送测试通知" % t)
    elif cmd == "":
        if sys.stdin.isatty():
            panel()
        else:
            print(render(collect(), color=False))
    else:
        print(__doc__)


if __name__ == "__main__":
    main()
