#!/bin/zsh
# 把 aw 接到 Claude Code hooks 上。用法：./install.sh 安装，./install.sh uninstall 卸载
set -e
S=~/.claude/settings.json
AW="$HOME/.local/bin/aw"
EVENTS='["SessionStart","UserPromptSubmit","PostToolUse","Notification","Stop","StopFailure","SessionEnd"]'

mkdir -p "${AW:h}"
ln -sf "${0:A:h}/aw" "$AW"
cp "$S" "$S.bak-aw-$(date +%Y%m%d%H%M%S)"

if [[ "$1" == "uninstall" ]]; then
  jq --arg cmd "$AW hook" '
    .hooks |= (with_entries(.value |= (map(.hooks |= map(select(.command != $cmd))) | map(select(.hooks | length > 0))))
               | with_entries(select(.value | length > 0)))
    | if .hooks == {} then del(.hooks) else . end' "$S" > "$S.new"
  mv "$S.new" "$S"
  claude config set -g preferredNotifChannel auto >/dev/null 2>&1 || true
  echo "已卸载 aw hooks（Claude 自带通知恢复为 auto）"
  exit 0
fi

jq --arg cmd "$AW hook" --argjson ev "$EVENTS" '
  .hooks = (.hooks // {})
  | reduce $ev[] as $e (.;
      .hooks[$e] = (((.hooks[$e] // []) | map(.hooks |= map(select(.command != $cmd))) | map(select(.hooks | length > 0)))
                    + [{matcher: "", hooks: [{type: "command", command: $cmd, async: true, timeout: 10}]}]))' "$S" > "$S.new"
jq -e '.hooks.Stop' "$S.new" >/dev/null
mv "$S.new" "$S"

# 关掉 Claude 自带的终端通知，避免和 aw 的提醒重复
claude config set -g preferredNotifChannel notifications_disabled >/dev/null 2>&1 || true
echo "已安装。之后新开的 Claude Code 会话生效（已开的会话重启后生效）。"
