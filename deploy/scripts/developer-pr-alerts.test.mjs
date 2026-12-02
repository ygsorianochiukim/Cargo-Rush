import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { DeveloperPrAlerts } from './developer-pr-alerts.mjs';

test('sends the PR summary and retries without sending a second successful alert', async () => {
  const directory = await mkdtemp(join(tmpdir(), 'cargo-pr-alerts-'));
  try {
    const webhook = 'https://discord.com/api/v10/webhooks/123456789012345678/mock-token';
    const pr = {
      number: 47, title: 'Fix sample', body: 'Ticket: id\n\nIssue\n\nExample\n\nChanges\n\nUpdated @everyone',
      state: 'OPEN', isDraft: true, changedFiles: 2, additions: 3, deletions: 1,
    };
    let attempts = 0;
    const send = async (url, options) => {
      assert.equal(url.search, '?wait=true');
      const payload = JSON.parse(options.body);
      assert.deepEqual(payload.allowed_mentions, { parse: [] });
      assert.equal(payload.embeds[0].url, 'https://github.com/owner/repo/pull/47');
      assert.match(payload.embeds[0].description, /Issue\n\nExample\n\nChanges/);
      assert.equal(payload.embeds[0].fields[1].value, '2 file(s) \u00b7 +3 \u22121');
      return new Response(null, { status: ++attempts === 1 ? 429 : 200 });
    };
    const alerts = new DeveloperPrAlerts(webhook, directory, send);
    await alerts.queue('owner/repo', pr);
    await assert.rejects(alerts.flush(), /Discord rejected/);

    const restarted = new DeveloperPrAlerts(webhook, directory, send);
    await restarted.queue('owner/repo', pr);
    await restarted.flush();
    await restarted.queue('owner/repo', pr);
    await restarted.flush();
    assert.equal(attempts, 2);
  } finally {
    await rm(directory, { recursive: true, force: true });
  }
});

test('alerts once per attempt when a ticket needs attention or a reply', async () => {
  const directory = await mkdtemp(join(tmpdir(), 'cargo-ticket-alerts-'));
  try {
    const messages = [];
    const alerts = new DeveloperPrAlerts('https://discord.com/api/v10/webhooks/123456789012345678/mock-token', directory, async (_url, options) => {
      messages.push(JSON.parse(options.body));
      return new Response(null, { status: 200 });
    });
    const ticket = { id: 'ticket-id', attempt: 'attempt-1', title: 'Double entry for position' };
    const page = 'https://app.example.test/developer-tickets';
    await alerts.queueAttention(ticket, 'needs_attention', page);
    await alerts.flush();
    await alerts.queueAttention(ticket, 'needs_attention', page);
    await alerts.queueAttention({ ...ticket, attempt: 'attempt-2' }, 'awaiting_reply', page);
    await alerts.flush();

    assert.equal(messages.length, 2);
    const [attention, reply] = messages.map((message) => message.embeds[0]);
    assert.match(attention.title, /^Needs attention/);
    assert.match(reply.title, /^Awaiting reply/);
    assert.equal(reply.url, page);
    assert.equal(reply.fields[0].value, ticket.id);
    assert.deepEqual(messages[0].allowed_mentions, { parse: [] });
  } finally {
    await rm(directory, { recursive: true, force: true });
  }
});
