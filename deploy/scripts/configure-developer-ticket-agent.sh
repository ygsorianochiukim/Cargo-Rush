#!/usr/bin/env bash
set -euo pipefail
umask 077

if [[ $EUID -ne 0 || $# -ne 1 ]]; then
  echo 'Usage: sudo bash configure-developer-ticket-agent.sh /path/to/github-app.pem | --rotate-openai-key' >&2
  exit 1
fi

config=/etc/cargo-developer-agent
test -s "$config/runner.env"

read_openai_key() {
  read -r -s -p 'OpenAI project API key: ' openai_key
  printf '\n'
  if [[ ! $openai_key =~ ^sk-[A-Za-z0-9_-]+$ ]]; then
    echo 'Enter a valid OpenAI project key.' >&2
    exit 1
  fi
  printf '%s' "$openai_key" | node --input-type=module -e '
    let key = "";
    for await (const chunk of process.stdin) key += chunk;
    try {
      const response = await fetch("https://api.openai.com/v1/models", {
        headers: { Authorization: "Bearer " + key },
        redirect: "error", signal: AbortSignal.timeout(12000),
      });
      if (!response.ok) {
        console.error("OpenAI rejected the key or model access (HTTP " + response.status + ").");
        process.exitCode = 1;
      }
      await response.body?.cancel();
    } catch {
      console.error("Could not reach OpenAI to verify the key.");
      process.exitCode = 1;
    }
  '
}

if [[ $1 == --rotate-openai-key ]]; then
  if [[ ! -s $config/credentials.env || ! -s $config/github-app.pem ]]; then
    echo 'Set up the GitHub App credentials before rotating the OpenAI key.' >&2
    exit 1
  fi
  read_openai_key
  replacement=$(mktemp "$config/credentials.XXXXXXXX")
  trap 'rm -f -- "$replacement"' EXIT
  sed '/^OPENAI_API_KEY=/d' "$config/credentials.env" > "$replacement"
  printf 'OPENAI_API_KEY=%s\n' "$openai_key" >> "$replacement"
  unset openai_key
  mv -- "$replacement" "$config/credentials.env"
  systemctl restart cargo-developer-agent.service
  systemctl is-active cargo-developer-agent.service
  exit
fi

if [[ -e $config/credentials.env || -e $config/github-app.pem ]]; then
  echo 'Credentials already exist. Use --rotate-openai-key to replace only the OpenAI key.' >&2
  exit 1
fi

openssl pkey -in "$1" -noout -check >/dev/null
read -r -p 'GitHub App ID: ' app_id
read -r -p 'GitHub App installation ID: ' installation_id

if [[ ! $app_id =~ ^[0-9]+$ || ! $installation_id =~ ^[0-9]+$ ]]; then
  echo 'Enter numeric GitHub App and installation IDs.' >&2
  exit 1
fi
read_openai_key

install -m 0600 "$1" "$config/github-app.pem"
printf 'GH_APP_ID=%s\nGH_APP_INSTALLATION_ID=%s\nOPENAI_API_KEY=%s\n' \
  "$app_id" "$installation_id" "$openai_key" > "$config/credentials.env"
unset openai_key
systemctl start cargo-developer-agent.service
systemctl is-active cargo-developer-agent.service
