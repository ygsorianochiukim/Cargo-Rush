# Cargo Interview

Cargo Interview is an Angular portal backed by CargoApi, like CargoMarketing and CargoShareholders. Applicants use the public application route. Staff use their Cargo Rush accounts for Recruiter review and Configuration.

## Local development

Use the same Node and PHP versions as the other Cargo Rush apps. In `CargoApi/.env`, set `INTERVIEW_COMPANY_CODE` to the code of an active company and set `INTERVIEW_URL=http://localhost:4175`. CargoApi uses the configured interview origin for cookie sign-in. Run `php artisan migrate`, start the API on `http://localhost:8000`, and run a queue worker for automatic assessment.

```powershell
cd CargoInterview
npm ci
npm start
```

Open [Cargo Interview](http://localhost:4175/). Applicants select from the configured company's active job positions in CargoApi. References and saved answers are restored when the applicant refreshes the same tab.

## Staff access and AI

Recruiter review requires `hr.view`. Generating assessments and saving hiring decisions require `hr.manage`. Configuration requires `company.manage`. Access follows the staff member's company.

In [Configuration](http://localhost:4175/configuration), set the OpenAI model and API token, then enable the AI follow-up and automatic verdict for new interviews. The token is encrypted by CargoApi. OpenAI receives the selected role and interview transcript. HR can review the final verdict and its supporting excerpts before saving a hiring decision. If the follow-up request fails, the applicant receives a fallback question.

## Import earlier interviews

For a portal that previously used the standalone SQLite database, run the import from `CargoApi` after migrating. Use the former `.data/interviews.sqlite` file or the database at the former `INTERVIEW_DB_PATH`.

```powershell
php artisan cargo:interviews-import /path/to/interviews.sqlite COMPANY_CODE
```

The import preserves application IDs, answers, transcripts, assessments and recruiter decisions. It skips rows already imported into the destination company. Staff sign in with their Cargo Rush accounts and can re-enter the AI model and token in Configuration.

## Deploy

The Deploy workflow builds and packages this portal with the other Angular apps. To serve it, pass its hostname as the optional sixth argument to `deploy/scripts/provision.sh`, route the hostname to the Interview port, then set `INTERVIEW_URL` in the GitHub deployment environment and `INTERVIEW_COMPANY_CODE` in `ENV_OVERRIDES`. For an existing standalone portal, import the SQLite data before routing applicants to the new app.
