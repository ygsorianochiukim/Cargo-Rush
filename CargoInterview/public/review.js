const byId = id => document.getElementById(id);
const signIn = byId('access-form');
const decisionForm = byId('decision-form');
let accessKey;
let aiAvailable;
let records = [];
let selected;
let inFlight = false;

async function request(path = '', body) {
  const headers = { Authorization: `Bearer ${accessKey}` };
  if (body) headers['Content-Type'] = 'application/json';
  const response = await fetch(`/api/review${path}`, {
    headers,
    ...(body && { method: 'POST', body: JSON.stringify(body) }),
  });
  const result = await response.json();
  if (!response.ok) throw new Error(result.error);
  return result;
}

function element(tag, text, className) {
  const node = document.createElement(tag);
  node.textContent = text;
  if (className) node.className = className;
  return node;
}

async function perform(button, task) {
  if (inFlight) return;
  inFlight = true;
  button.disabled = true;
  const errorNotice = byId('review-error');
  errorNotice.hidden = true;
  try {
    await task();
  } catch (error) {
    errorNotice.textContent = error.message;
    errorNotice.hidden = false;
    errorNotice.scrollIntoView({ block: 'nearest' });
  } finally {
    inFlight = false;
    button.disabled = false;
  }
}

function renderQueue() {
  const list = byId('records');
  list.replaceChildren();
  byId('empty').hidden = records.length > 0;
  for (const record of records) {
    const button = element('button', '', 'record');
    button.type = 'button';
    button.append(element('strong', record.name), element('span', `${record.role} · ${record.decision || 'Awaiting review'}`));
    if (selected?.id === record.id) button.setAttribute('aria-current', 'true');
    button.addEventListener('click', () => perform(button, async () => {
      selected = await request(`/${record.id}`);
      renderRecord();
      renderQueue();
      byId('record-name').focus();
    }));
    const item = element('li', '');
    item.append(button);
    list.append(item);
  }
}

function renderTranscript() {
  const list = byId('transcript');
  list.replaceChildren();
  byId('generate').hidden = !aiAvailable || Boolean(selected.assessment);
  byId('ai-status').textContent = selected.assessment
    ? 'AI notes are shown beside the original answers for your review.'
    : aiAvailable ? 'Generate notes to identify evidence and possible follow-up questions.' : 'AI notes are unavailable. You can review the transcript and record a decision.';
  selected.transcript.forEach(({ competency, prompt, answer }, index) => {
    const item = element('li', '');
    item.append(element('p', competency, 'eyebrow'), element('h4', prompt), element('p', answer, 'answer-text'));
    const notes = selected.assessment?.[index];
    if (notes) {
      const block = element('div', '', 'notes');
      block.append(element('h5', 'AI evidence notes'), element('p', notes.observation));
      if (notes.evidence) block.append(element('blockquote', notes.evidence));
      if (notes.followUp) block.append(element('p', `Follow-up — ${notes.followUp}`));
      item.append(block);
    }
    list.append(item);
  });
}

function renderRecord() {
  byId('details').hidden = false;
  byId('record-name').textContent = selected.name;
  byId('record-meta').textContent = `${selected.reference} · ${selected.role} · ${new Date(selected.submittedAt).toLocaleDateString()}`;
  const application = byId('application-details');
  const data = selected.application;
  application.replaceChildren();
  for (const [label, value] of [
    ['Email', data.email], ['Phone', data.phone], ['Education', data.education],
    ['School or program', data.school], ['Relevant experience', data.years],
    ['Experience summary', data.experience], ['License status', data.licenseStatus],
    ['License class', data.licenseClass], ['Expiration date', data.licenseExpiry],
  ]) {
    if (!value) continue;
    const group = element('div', '');
    group.append(element('dt', label), element('dd', value));
    application.append(group);
  }
  renderTranscript();
  decisionForm.elements.decision.value = selected.decision || '';
  decisionForm.elements.note.value = selected.reviewerNote;
  byId('save-status').textContent = '';
}

signIn.addEventListener('submit', event => {
  event.preventDefault();
  perform(event.submitter, async () => {
    accessKey = signIn.elements.key.value.trim();
    const data = await request();
    records = data.interviews;
    aiAvailable = data.aiAvailable;
    signIn.reset();
    byId('access').hidden = true;
    byId('queue').hidden = false;
    byId('sign-out').hidden = false;
    renderQueue();
    (byId('records').querySelector('button') || byId('sign-out')).focus();
  });
});

byId('sign-out').addEventListener('click', () => {
  if (!inFlight) location.reload();
});

byId('generate').addEventListener('click', event => perform(event.currentTarget, async () => {
  byId('ai-status').textContent = 'Generating AI notes…';
  try {
    selected = await request(`/${selected.id}/assessment`, {});
  } finally {
    renderTranscript();
  }
}));

decisionForm.addEventListener('submit', event => {
  event.preventDefault();
  perform(event.submitter, async () => {
    byId('save-status').textContent = '';
    selected = await request(`/${selected.id}/decision`, Object.fromEntries(new FormData(decisionForm)));
    records.find(record => record.id === selected.id).decision = selected.decision;
    renderQueue();
    byId('save-status').textContent = 'Decision saved.';
  });
});
