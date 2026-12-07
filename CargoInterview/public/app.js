const byId = id => document.getElementById(id);
const form = byId('application-form');
const positionSelect = form.elements.role;
const start = byId('start');
const answer = byId('answer');
const storageKey = 'cargo-interview-id';
let id = sessionStorage.getItem(storageKey);
let current;

async function request(method, action = '', body) {
  const response = await fetch(`/api/interviews/${id}${action}`, {
    method,
    ...(body && { headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }),
  });
  const result = await response.json();
  if (!response.ok) throw Object.assign(new Error(result.error), { status: response.status });
  return result;
}

function displayError(message) {
  const error = byId('page-error');
  error.textContent = message;
  error.hidden = !message;
  if (message) error.scrollIntoView({ block: 'nearest' });
}

async function loadPositions() {
  start.disabled = true;
  positionSelect.disabled = true;
  positionSelect.replaceChildren(new Option('Loading positions…', ''));
  try {
    const response = await fetch('/api/positions');
    if (!response.ok) throw new Error('Positions could not be loaded.');
    const positions = await response.json();
    positionSelect.replaceChildren(new Option(positions.length ? 'Select a position' : 'No positions available', ''));
    for (const { id, title } of positions) positionSelect.add(new Option(title, id));
    start.disabled = positionSelect.disabled = positions.length === 0;
  } catch {
    positionSelect.replaceChildren(new Option('Positions unavailable', ''));
    displayError('Job positions could not be loaded. Reload the page to try again.');
  }
}

function show(stage, focusId) {
  for (const section of ['application', 'interview', 'complete']) {
    byId(section).hidden = section !== stage;
  }
  for (const step of ['application', 'interview']) {
    const item = byId(`step-${step}`);
    if (step === stage) item.setAttribute('aria-current', 'step');
    else item.removeAttribute('aria-current');
    const done = stage === 'complete' || (stage === 'interview' && step === 'application');
    item.classList.toggle('done', done);
    item.querySelector('.step-number').textContent = done ? '✓' : step === 'application' ? '1' : '2';
  }
  if (focusId) byId(focusId).focus();
}

function render(state) {
  current = state;
  if (state.completed) {
    byId('reference').textContent = state.reference;
    show('complete', 'complete-title');
    return;
  }
  byId('progress').max = state.total;
  byId('progress').value = state.answered;
  byId('question-progress').textContent = `Question ${state.answered + 1} of ${state.total}`;
  byId('interview-role').textContent = state.role;
  byId('competency').textContent = state.question.competency;
  byId('question-text').textContent = state.question.prompt;
  byId('next').textContent = state.answered + 1 === state.total ? 'Submit interview →' : 'Next question →';
  show('interview', 'question-text');
}

function updateLicense() {
  const showDetails = ['Current', 'Expired'].includes(byId('license-status').value);
  const details = byId('license-details');
  details.hidden = !showDetails;
  for (const input of details.querySelectorAll('input')) input.disabled = !showDetails;
}

byId('license-status').addEventListener('change', updateLicense);
updateLicense();

form.addEventListener('submit', async event => {
  event.preventDefault();
  start.disabled = true;
  displayError('');
  try {
    if (!id) {
      id = crypto.randomUUID();
      sessionStorage.setItem(storageKey, id);
    }
    const application = Object.fromEntries(new FormData(form));
    application.acknowledged = form.elements.acknowledged.checked;
    const state = await request('PUT', '', application);
    form.reset();
    updateLicense();
    render(state);
  } catch (error) {
    displayError(error.message);
  } finally {
    start.disabled = false;
  }
});

byId('answer-form').addEventListener('submit', async event => {
  event.preventDefault();
  const next = byId('next');
  const text = answer.value.trim();
  if (!text) {
    displayError('Enter an answer before continuing.');
    answer.focus();
    return;
  }
  next.disabled = true;
  answer.readOnly = true;
  displayError('');
  try {
    const state = await request('POST', '/answers', { index: current.answered, answer: text });
    answer.value = '';
    render(state);
  } catch (error) {
    displayError(error.message);
  } finally {
    next.disabled = false;
    answer.readOnly = false;
  }
});

byId('new-application').addEventListener('click', () => {
  sessionStorage.removeItem(storageKey);
  id = null;
  show('application', 'application-title');
  void loadPositions();
});

if (id) {
  byId('start').disabled = true;
  try {
    render(await request('GET'));
  } catch (error) {
    if (error.status === 404) {
      sessionStorage.removeItem(storageKey);
      id = null;
    } else {
      displayError(error.message);
    }
  }
}
if (!current) await loadPositions();
