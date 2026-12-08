import { Routes } from '@angular/router';

import { authGuard } from './services/identity/auth.guard';

export const routes: Routes = [
  { path: '', pathMatch: 'full', title: 'Apply · Cargo Rush', loadComponent: () => import('./pages/interview/interview.page').then(m => m.InterviewPage) },
  { path: 'login', title: 'Sign in · Cargo Rush', loadComponent: () => import('./pages/auth/login.page').then(m => m.LoginPage) },
  { path: 'review', title: 'Recruiter review · Cargo Rush', canActivate: [authGuard], loadComponent: () => import('./pages/review/review.page').then(m => m.ReviewPage) },
  { path: 'configuration', title: 'Interview configuration · Cargo Rush', canActivate: [authGuard], loadComponent: () => import('./pages/configuration/configuration.page').then(m => m.ConfigurationPage) },
  { path: '**', redirectTo: '' },
];
