import { createServer } from 'node:http';
import { mkdirSync, readFileSync } from 'node:fs';
import { dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { DatabaseSync } from 'node:sqlite';
import { createAssessor } from './assessment.mjs';
import { createConfiguration, digestKey, hasAccess } from './configuration.mjs';
import { availablePositions } from './positions.mjs';
import { questionsFor, roles } from './questions.mjs';

const dataPath = process.env.INTERVIEW_DB_PATH || fileURLToPath(new URL('./.data/interviews.sqlite', import.meta.url));
if (dataPath !== ':memory:') mkdirSync(dirname(dataPath), { recursive: true, mode: 0o700 });
const db = new DatabaseSync(dataPath);
db.exec(`
  CREATE TABLE IF NOT EXISTS interviews (
    id TEXT PRIMARY KEY,
    application TEXT NOT NULL,
    questions TEXT NOT NULL,
    answers TEXT NOT NULL DEFAULT '[]',
    created_at TEXT NOT NULL,
    submitted_at TEXT,
    assessment TEXT,
    decision TEXT,
    reviewer_note TEXT
  )
`);

const configuration = createConfiguration(db, dataPath, process.env);
const adminKey = process.env.CONFIG_ACCESS_KEY?.trim();
const adminHash = adminKey ? digestKey(adminKey) : '';
const assessmentsInProgress = new Set();
const candidateId = '[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';
const candidateRoute = new RegExp(`^/api/interviews/(${candidateId})(/answers)?$`);
const reviewRoute = new RegExp(`^/api/review/(${candidateId})(/assessment|/decision)?$`);
const dateFormat = /^\d{4}-\d{2}-\d{2}$/;
const readInterview = db.prepare('SELECT * FROM interviews WHERE id = ?');
const positionsPath = process.env.INTERVIEW_POSITIONS_PATH;

const pages = {
  '/': ['index.html', 'text/html'],
  '/review': ['review.html', 'text/html'],
  '/configuration': ['configuration.html', 'text/html'],
  '/app.js': ['app.js', 'text/javascript'],
  '/review.js': ['review.js', 'text/javascript'],
  '/configuration.js': ['configuration.js', 'text/javascript'],
  '/styles.css': ['styles.css', 'text/css'],
  '/brand/logo-mark.png': ['brand/logo-mark.png', 'image/png'],
  '/brand/RaceSport.ttf': ['brand/RaceSport.ttf', 'font/ttf'],
};

class RequestError extends Error {
  constructor(status, message) {
    super(message);
    this.status = status;
  }
}

function send(response, status, body) {
  response.writeHead(status, { 'Content-Type': 'application/json; charset=utf-8' });
  response.end(JSON.stringify(body));
}

async function readJson(request) {
  if (request.headers['content-type']?.split(';')[0] !== 'application/json') {
    throw new RequestError(415, 'Send application/json.');
  }
  const chunks = [];
  let size = 0;
  for await (const chunk of request.iterator({ destroyOnReturn: false })) {
    size += chunk.length;
    if (size > 24_000) {
      request.resume();
      throw new RequestError(413, 'This submission is too large.');
    }
    chunks.push(chunk);
  }
  try {
    const data = JSON.parse(Buffer.concat(chunks).toString('utf8'));
    if (data && typeof data === 'object' && !Array.isArray(data)) return data;
  } catch {
    // Return a validation error for invalid JSON.
  }
  throw new RequestError(400, 'The submitted data could not be read.');
}

function field(data, key, label, max, required = false) {
  const raw = data[key] ?? '';
  const value = typeof raw === 'string' ? raw.trim() : null;
  if (value === null || value.length > max || (required && !value)) {
    throw new RequestError(422, `Enter a valid ${label} (up to ${max} characters).`);
  }
  return value;
}

async function positionsForApplication() {
  try {
    return await availablePositions(positionsPath);
  } catch {
    throw new RequestError(503, 'Job positions are temporarily unavailable. Try again shortly.');
  }
}

function applicationFrom(data, positions) {
  const role = field(data, 'role', 'position', 64, true);
  const email = field(data, 'email', 'email address', 254, true);
  const education = field(data, 'education', 'education level', 60, true);
  const years = field(data, 'years', 'experience range', 30, true);
  const licenseStatus = field(data, 'licenseStatus', 'license status', 30, true);
  const position = positions.find(option => option.id === role);
  if (!position) throw new RequestError(422, 'Choose a currently available position.');
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) throw new RequestError(422, 'Enter a valid email address.');
  if (!['Secondary school', 'Vocational or technical', 'Some college', 'College degree', 'Postgraduate degree', 'Other'].includes(education)) {
    throw new RequestError(422, 'Choose an education level.');
  }
  if (!['None yet', 'Under 1 year', '1–3 years', '4–7 years', '8+ years'].includes(years)) {
    throw new RequestError(422, 'Choose an experience range.');
  }
  if (!['Current', 'Expired', 'In progress', 'None', 'Not applicable'].includes(licenseStatus)) {
    throw new RequestError(422, 'Choose a license status.');
  }
  const hasLicense = ['Current', 'Expired'].includes(licenseStatus);
  const expiry = hasLicense ? field(data, 'licenseExpiry', 'expiration date', 10) : '';
  if (expiry) {
    const date = new Date(expiry);
    if (!dateFormat.test(expiry) || !Number.isFinite(date.valueOf()) || date.toISOString().slice(0, 10) !== expiry) {
      throw new RequestError(422, 'Enter a valid license expiration date.');
    }
  }
  if (data.acknowledged !== true) throw new RequestError(422, 'Acknowledge how your application will be used.');

  return {
    name: field(data, 'name', 'full name', 120, true),
    email,
    phone: field(data, 'phone', 'phone number', 40),
    role,
    positionTitle: position.title,
    education,
    school: field(data, 'school', 'school or program', 180),
    years,
    experience: field(data, 'experience', 'experience summary', 1600),
    licenseStatus,
    licenseClass: hasLicense ? field(data, 'licenseClass', 'license class', 100) : '',
    licenseExpiry: expiry,
  };
}

function getInterview(id) {
  const row = readInterview.get(id);
  if (!row) throw new RequestError(404, 'This interview could not be found.');
  return row;
}

function candidateView(row) {
  const answers = JSON.parse(row.answers);
  const questions = JSON.parse(row.questions);
  return {
    role: positionTitleOf(JSON.parse(row.application)),
    reference: referenceFor(row.id),
    answered: answers.length,
    total: questions.length,
    question: row.submitted_at ? null : questions[answers.length],
    completed: Boolean(row.submitted_at),
  };
}

function positionTitleOf(application) {
  return application.positionTitle ?? roles[application.role]?.title ?? application.role;
}

function referenceFor(id) {
  return `CR-${id.slice(0, 8).toUpperCase()}`;
}

function reviewSummary(row) {
  const application = JSON.parse(row.application);
  return {
    id: row.id, reference: referenceFor(row.id), name: application.name,
    role: positionTitleOf(application), submittedAt: row.submitted_at, decision: row.decision,
  };
}

function transcriptFor(row) {
  const answers = JSON.parse(row.answers);
  return JSON.parse(row.questions).map((question, index) => ({ ...question, answer: answers[index] }));
}

function reviewDetails(row) {
  return {
    ...reviewSummary(row),
    application: JSON.parse(row.application),
    transcript: transcriptFor(row),
    assessment: row.assessment ? JSON.parse(row.assessment) : null,
    reviewerNote: row.reviewer_note || '',
  };
}

function verifyReviewer(request) {
  const hash = configuration.reviewerHash();
  if (!hash) throw new RequestError(503, 'Recruiter access is disabled. Ask an administrator to set a recruiter key.');
  if (!hasAccess(request.headers.authorization, hash)) {
    throw new RequestError(401, 'Enter a valid recruiter access key.');
  }
}

async function handleConfiguration(request, response) {
  if (!adminHash) throw new RequestError(503, 'Set CONFIG_ACCESS_KEY in the server environment to enable configuration.');
  if (!hasAccess(request.headers.authorization, adminHash)) {
    throw new RequestError(401, 'Enter a valid administrator access key.');
  }
  if (request.method === 'GET') return send(response, 200, configuration.status());
  if (request.method !== 'PUT') throw new RequestError(405, 'Method not allowed.');

  const data = await readJson(request);
  const model = field(data, 'model', 'OpenAI model', 120, true);
  const openAiKey = field(data, 'openAiKey', 'OpenAI API key', 512);
  const reviewerKey = field(data, 'reviewerKey', 'recruiter access key', 256);
  if (!/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/.test(model)) {
    throw new RequestError(422, 'Enter a valid OpenAI model ID.');
  }
  if (openAiKey && !/^[!-~]+$/.test(openAiKey)) {
    throw new RequestError(422, 'Enter an OpenAI API key without spaces.');
  }
  if (reviewerKey && (!/^[!-~]{16,256}$/.test(reviewerKey) || digestKey(reviewerKey) === adminHash)) {
    throw new RequestError(422, 'Use a separate recruiter key with at least 16 characters and no spaces.');
  }
  const { aiEnabled, clearOpenAiKey, clearReviewerKey } = data;
  if ([aiEnabled, clearOpenAiKey, clearReviewerKey].some(value => typeof value !== 'boolean')) {
    throw new RequestError(422, 'Choose valid settings.');
  }
  if ((clearOpenAiKey && openAiKey) || (clearReviewerKey && reviewerKey)) {
    throw new RequestError(422, 'Choose either a replacement or removal for each key.');
  }
  return send(response, 200, configuration.save({ aiEnabled, model, openAiKey, clearOpenAiKey, reviewerKey, clearReviewerKey }));
}

async function handleReview(request, response, path) {
  verifyReviewer(request);
  if (path === '/api/review' && request.method === 'GET') {
    const rows = db.prepare('SELECT * FROM interviews WHERE submitted_at IS NOT NULL ORDER BY submitted_at DESC').all();
    const { aiEnabled, openAiKeySet } = configuration.status();
    return send(response, 200, { aiAvailable: aiEnabled && openAiKeySet, interviews: rows.map(reviewSummary) });
  }
  const match = reviewRoute.exec(path);
  if (!match) throw new RequestError(404, 'Page not found.');
  const [, id, action] = match;
  const row = getInterview(id);
  if (!row.submitted_at) throw new RequestError(404, 'This interview has not been submitted.');
  if (!action && request.method === 'GET') return send(response, 200, reviewDetails(row));
  if (action === '/decision' && request.method === 'POST') {
    const data = await readJson(request);
    if (!['Advance', 'Follow up', 'Decline'].includes(data.decision)) throw new RequestError(422, 'Choose a review decision.');
    const note = field(data, 'note', 'review note', 2000);
    db.prepare('UPDATE interviews SET decision = ?, reviewer_note = ? WHERE id = ?').run(data.decision, note, id);
    return send(response, 200, reviewDetails(getInterview(id)));
  }
  if (action === '/assessment' && request.method === 'POST') {
    if (row.assessment) return send(response, 200, reviewDetails(row));
    const credentials = configuration.aiCredentials();
    if (!credentials) throw new RequestError(503, 'AI assessment is disabled on this server.');
    if (assessmentsInProgress.has(id)) throw new RequestError(409, 'An assessment is already in progress. Try again shortly.');
    assessmentsInProgress.add(id);
    try {
      const assess = createAssessor(credentials);
      const notes = await assess(reviewSummary(row).role, transcriptFor(row));
      db.prepare('UPDATE interviews SET assessment = ? WHERE id = ?').run(JSON.stringify(notes), id);
      return send(response, 200, reviewDetails(getInterview(id)));
    } catch (error) {
      console.error('Interview assessment failed:', error.name);
      throw new RequestError(502, 'AI notes are temporarily unavailable. You can retry or continue reviewing the transcript.');
    } finally {
      assessmentsInProgress.delete(id);
    }
  }
  throw new RequestError(404, 'Page not found.');
}

async function handle(request, response) {
  response.setHeader('Cache-Control', 'no-store');
  response.setHeader('X-Content-Type-Options', 'nosniff');
  response.setHeader('Referrer-Policy', 'no-referrer');
  response.setHeader('Content-Security-Policy', "default-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
  const path = new URL(request.url, 'http://localhost').pathname;

  if (request.method === 'GET' && Object.hasOwn(pages, path)) {
    const [file, mime] = pages[path];
    response.writeHead(200, { 'Content-Type': mime.startsWith('text/') ? `${mime}; charset=utf-8` : mime });
    return response.end(readFileSync(new URL(`./public/${file}`, import.meta.url)));
  }
  if (path === '/health' && request.method === 'GET') return send(response, 200, { ok: true });
  if (path === '/api/positions' && request.method === 'GET') return send(response, 200, await positionsForApplication());
  if (path === '/api/configuration') return handleConfiguration(request, response);
  if (path === '/api/review' || path.startsWith('/api/review/')) return handleReview(request, response, path);

  const match = candidateRoute.exec(path);
  if (!match) throw new RequestError(404, 'Page not found.');
  const [, id, action] = match;
  if (!action && request.method === 'PUT') {
    const data = await readJson(request);
    const existing = readInterview.get(id);
    if (existing) return send(response, 200, candidateView(existing));
    const application = applicationFrom(data, await positionsForApplication());
    db.prepare('INSERT OR IGNORE INTO interviews (id, application, questions, created_at) VALUES (?, ?, ?, ?)')
      .run(id, JSON.stringify(application), JSON.stringify(questionsFor(application.role, application.positionTitle)), new Date().toISOString());
    return send(response, 200, candidateView(getInterview(id)));
  }
  if (!action && request.method === 'GET') return send(response, 200, candidateView(getInterview(id)));
  if (action && request.method === 'POST') {
    const data = await readJson(request);
    const answer = field(data, 'answer', 'interview answer', 2400, true);
    const row = getInterview(id);
    const state = candidateView(row);
    if (!Number.isInteger(data.index) || data.index < 0 || data.index >= state.total) {
      throw new RequestError(422, 'Choose a valid interview question.');
    }
    if (data.index < state.answered && JSON.parse(row.answers)[data.index] === answer) return send(response, 200, state);
    if (state.completed || data.index !== state.answered) throw new RequestError(409, 'The interview has moved to another question. Reload to continue.');
    const answers = [...JSON.parse(row.answers), answer];
    const submitted = answers.length === state.total ? new Date().toISOString() : null;
    db.prepare('UPDATE interviews SET answers = ?, submitted_at = ? WHERE id = ?')
      .run(JSON.stringify(answers), submitted, id);
    return send(response, 200, candidateView(getInterview(id)));
  }
  throw new RequestError(404, 'Page not found.');
}

const host = process.env.HOST || '127.0.0.1';
const port = Number(process.env.PORT || 4175);
createServer(async (request, response) => {
  try {
    await handle(request, response);
  } catch (error) {
    if (response.destroyed || response.headersSent) return;
    if (error instanceof RequestError) return send(response, error.status, { error: error.message });
    console.error('Interview request failed:', error.name);
    send(response, 500, { error: 'The server could not complete this request. Try again.' });
  }
}).listen(port, host, () => console.log(`Cargo Interview listening at http://${host}:${port}`));
