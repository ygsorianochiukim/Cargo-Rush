import { createHash, randomUUID } from 'node:crypto';
import { access, mkdir, readFile, readdir, rename, unlink, writeFile } from 'node:fs/promises';
import { join } from 'node:path';

function prAlert(repository, pr) {
  const summary = pr.body?.replace(/^Ticket: [0-9a-z]+\s*/i, '').trim();
  const description = summary?.length > 3800 ? summary.slice(0, 3800) + '\n\nSee the PR for the rest.' : summary;
  const fields = [{ name: 'Status', value: pr.isDraft ? 'Draft · awaiting review' : pr.state, inline: true }];
  if (Number.isInteger(pr.changedFiles) && Number.isInteger(pr.additions) && Number.isInteger(pr.deletions)) {
    fields.push({ name: 'Diff', value: `${pr.changedFiles} file(s) · +${pr.additions} −${pr.deletions}`, inline: true });
  }

  return {
    allowed_mentions: { parse: [] },
    embeds: [{
      title: `PR #${pr.number} · ${pr.title || 'Developer agent fix'}`.slice(0, 250),
      description: description || 'Open the pull request to see the description and changes.',
      url: `https://github.com/${repository}/pull/${pr.number}`,
      color: 0x15589c,
      fields,
    }],
  };
}

function attentionAlert(ticket, status, ticketsUrl) {
  const awaitingReply = status === 'awaiting_reply';
  let pageUrl;
  if (ticketsUrl) {
    try {
      const url = new URL(ticketsUrl);
      if (url.protocol === 'https:' && !url.username && !url.password) pageUrl = url.href;
    } catch {
      // A malformed optional link should not prevent sending the alert.
    }
  }
  return {
    allowed_mentions: { parse: [] },
    embeds: [{
      title: `${awaitingReply ? 'Awaiting reply' : 'Needs attention'} · ${ticket.title || 'Developer ticket'}`.slice(0, 250),
      description: awaitingReply
        ? 'The agent asked a question. Open the ticket conversation to reply and resume work.'
        : 'The agent stopped without a pull request. Open the ticket to review the update, reply, or retry.',
      ...(pageUrl && { url: pageUrl }),
      color: 0xd97706,
      fields: [{ name: 'Ticket', value: ticket.id }],
    }],
  };
}

export class DeveloperPrAlerts {
  constructor(webhook, directory, send = fetch) {
    let url;
    try {
      url = new URL(webhook);
    } catch {
      throw new Error('Invalid developer PR Discord webhook.');
    }
    if (url.origin !== 'https://discord.com' || url.username || url.password ||
        !/^\/api\/(?:v10\/)?webhooks\/\d{17,20}\/[\w-]+$/.test(url.pathname)) {
      throw new Error('Invalid developer PR Discord webhook.');
    }
    url.search = '?wait=true';
    url.hash = '';
    this.url = url;
    this.directory = directory;
    this.send = send;
  }

  async queue(repository, pr) {
    return this.queuePayload(`${repository.toLowerCase()}#${pr.number}`, prAlert(repository, pr));
  }

  async queueAttention(ticket, status, ticketsUrl) {
    return this.queuePayload(`ticket:${ticket.id}:${ticket.attempt}`, attentionAlert(ticket, status, ticketsUrl));
  }

  async queuePayload(delivery, payload) {
    await mkdir(this.directory, { recursive: true, mode: 0o700 });
    const key = createHash('sha256').update(delivery).digest('hex');
    for (const state of ['sent', 'pending']) {
      if (await access(join(this.directory, key + '.' + state)).then(() => true, (error) => {
        if (error.code !== 'ENOENT') throw error;
        return false;
      })) return;
    }
    const temp = join(this.directory, randomUUID() + '.tmp');
    try {
      await writeFile(temp, JSON.stringify(payload), { mode: 0o600, flag: 'wx' });
      await rename(temp, join(this.directory, key + '.pending'));
    } finally {
      await unlink(temp).catch((error) => {
        if (error.code !== 'ENOENT') throw error;
      });
    }
  }

  async flush() {
    const entries = await readdir(this.directory).catch((error) => {
      if (error.code !== 'ENOENT') throw error;
      return [];
    });
    const sent = new Set(entries.filter((entry) => entry.endsWith('.sent')));
    const pending = entries.filter((entry) => /^[0-9a-f]{64}\.pending$/.test(entry));
    for (const entry of pending.slice(0, 10)) {
      const file = join(this.directory, entry);
      const receipt = entry.replace(/\.pending$/, '.sent');
      if (sent.has(receipt)) {
        await unlink(file);
        continue;
      }
      const response = await this.send(this.url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: await readFile(file, 'utf8'),
        redirect: 'error',
        signal: AbortSignal.timeout(15_000),
      });
      await response.body?.cancel();
      if (!response.ok) throw new Error('Discord rejected a developer ticket alert.');
      await rename(file, join(this.directory, receipt));
    }
  }
}
