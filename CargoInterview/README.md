# Cargo Interview

Standalone Cargo Rush application and written interview portal. Applicants enter contact information, education, work experience, and the status of any relevant license. Submitting the form opens the first of four interview questions. Answers are saved as applicants go, and refreshing the same tab resumes the interview.

## Run locally

Use Node.js 24 or newer. There are no npm dependencies to install.

```powershell
cd CargoInterview
Copy-Item .env.example .env
npm start
```

Open [the applicant form](http://127.0.0.1:4175/).

## Configure the portal

Set `CONFIG_ACCESS_KEY` in `.env` to a random administrator key and restart the server. Generate a key with:

```powershell
node -e "console.log(require('node:crypto').randomBytes(32).toString('hex'))"
```

Sign in at [`/configuration`](http://127.0.0.1:4175/configuration) with that administrator key. You can set or remove the OpenAI API key, choose the model, enable or disable AI notes, and set or revoke the separate access key for [recruiter review](http://127.0.0.1:4175/review). Changes take effect when saved. A deployment with an HTTPS domain can use the same `/configuration` path on that domain.

Settings saved in the portal override the corresponding `OPENAI_API_KEY`, `OPENAI_MODEL`, and `REVIEW_ACCESS_KEY` fallback values from `.env`. Recruiters can see completed applications, read transcripts and save a decision with notes. When they generate AI notes, the request includes the selected role and interview questions and answers. The application form stays in the local database.

## Storage

The server stores applications, transcripts, evidence notes and decisions in `.data/interviews.sqlite`. It has its own database and recruiter access key. CargoUI's Applicants module and CargoApi are independent. Set `INTERVIEW_DB_PATH` to an absolute path to use a different persistent data directory. The default listener is local only. Before exposing it to applicants over a network, use HTTPS and restrict access to the database and recruiter key.

The database stores a hash of the recruiter key and encrypts OpenAI keys saved in the portal using `interviews.sqlite.settings-key` beside the database. Keep the settings-key file private and include it in a protected backup when moving or restoring the database. The administrator key remains in the server environment.
