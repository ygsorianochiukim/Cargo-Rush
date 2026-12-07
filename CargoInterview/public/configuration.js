const byId = id => document.getElementById(id);
const access = byId('configuration-access-form');
const settings = byId('settings-form');
const feedback = byId('configuration-status');
let administratorKey;

async function request(data) {
  const headers = { Authorization: `Bearer ${administratorKey}` };
  if (data) headers['Content-Type'] = 'application/json';
  const response = await fetch('/api/configuration', {
    headers,
    ...(data && { method: 'PUT', body: JSON.stringify(data) }),
  });
  const result = await response.json();
  if (!response.ok) throw new Error(result.error);
  return result;
}

async function perform(form, task) {
  const controls = [...form.elements].filter(control => !control.disabled);
  const errorNotice = byId('configuration-error');
  errorNotice.hidden = true;
  feedback.textContent = '';
  for (const control of controls) control.disabled = true;
  try {
    await task();
  } catch (error) {
    errorNotice.textContent = error.message;
    errorNotice.hidden = false;
    errorNotice.scrollIntoView({ block: 'nearest' });
  } finally {
    for (const control of controls) control.disabled = false;
  }
}

function render(data) {
  settings.reset();
  settings.elements.aiEnabled.checked = data.aiEnabled;
  settings.elements.model.value = data.model;
  byId('openai-key-status').textContent = data.openAiKeySet
    ? 'An API key is set. Leave this field blank to keep it.'
    : 'An API key is needed to generate AI notes.';
  byId('reviewer-key-status').textContent = data.reviewerKeySet
    ? 'Recruiter access is enabled. Leave this field blank to keep the current key.'
    : 'Set a key with at least 16 characters to enable recruiter access.';
  byId('remove-openai').hidden = !data.openAiKeySet;
  byId('remove-reviewer').hidden = !data.reviewerKeySet;
}

access.addEventListener('submit', event => {
  event.preventDefault();
  administratorKey = access.elements.key.value.trim();
  perform(access, async () => {
    render(await request());
    access.reset();
    byId('configuration-access').hidden = true;
    byId('settings').hidden = false;
    byId('sign-out').hidden = false;
    byId('settings-title').focus();
  });
});

settings.addEventListener('submit', event => {
  event.preventDefault();
  const { aiEnabled, model, openAiKey, clearOpenAiKey, reviewerKey, clearReviewerKey } = settings.elements;
  const data = {
    aiEnabled: aiEnabled.checked,
    model: model.value,
    openAiKey: openAiKey.value,
    clearOpenAiKey: clearOpenAiKey.checked,
    reviewerKey: reviewerKey.value,
    clearReviewerKey: clearReviewerKey.checked,
  };
  perform(settings, async () => {
    render(await request(data));
    feedback.textContent = 'Settings saved.';
  });
});

byId('sign-out').addEventListener('click', () => location.reload());
