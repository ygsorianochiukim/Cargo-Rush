import { bootstrapApplication } from '@angular/platform-browser';
import { provideHttpClient } from '@angular/common/http';
import { provideRouter } from '@angular/router';
import { App } from './app/app';
import { Builder } from './app/builder';
import { RateCards } from './app/rate-cards';
import { SavedQuotes } from './app/saved-quotes';

bootstrapApplication(App, {
  providers: [provideHttpClient(), provideRouter([
    { path: 'quotations', component: Builder, title: 'New quotation · Cargo Rush' },
    { path: 'rate-cards/trucking', title: 'Trucking rates · Cargo Rush',
      loadComponent: () => import('./app/trucking-rate-cards').then((module) => module.TruckingRateCards) },
    { path: 'rate-cards', component: RateCards, title: 'Rate cards · Cargo Rush' },
    { path: 'saved', component: SavedQuotes, title: 'Saved quotations · Cargo Rush' },
    {
      path: 'settings', title: 'Quotation settings · Cargo Rush',
      loadComponent: () => import('./app/quotation-settings-page').then((module) => module.QuotationSettingsPage),
    },
    { path: '', redirectTo: 'quotations', pathMatch: 'full' },
    { path: '**', redirectTo: 'quotations' },
  ])],
}).catch(console.error);
