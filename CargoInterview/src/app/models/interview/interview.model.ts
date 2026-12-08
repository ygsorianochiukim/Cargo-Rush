export interface Position {
  id: string;
  title: string;
}

export interface Application {
  name: string;
  email: string;
  phone: string;
  role: string;
  education: string;
  school: string;
  years: string;
  experience: string;
  licenseStatus: string;
  licenseClass: string;
  licenseExpiry: string;
}

export interface Question {
  competency: string;
  prompt: string;
}

type InterviewTurn = Question & { answer: string };

export interface CandidateState {
  role: string;
  reference: string;
  answered: number;
  total: number;
  transcript: InterviewTurn[];
  question: Question | null;
  preparing?: boolean;
  completed: boolean;
}

export type Decision = 'Advance' | 'Follow up' | 'Decline';

export interface InterviewSummary {
  id: string;
  reference: string;
  role: string;
  name: string;
  submittedAt: string;
  decision: Decision | null;
}

export interface InterviewDetails extends InterviewSummary {
  application: Application;
  transcript: InterviewTurn[];
  assessment: { observation: string; evidence: string; followUp: string }[] | null;
  interviewVerdict: { result: 'Pass' | 'Fail' | null; label: string; rationale: string } | null;
  reviewerNote: string;
}

export interface InterviewSettings {
  model: string;
  apiTokenSet: boolean;
  interviewEnabled: boolean;
  reviewEnabled: boolean;
}
