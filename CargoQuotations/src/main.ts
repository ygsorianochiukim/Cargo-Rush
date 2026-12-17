import { bootstrapApplication } from '@angular/platform-browser';
import { provideRouter } from '@angular/router';
import { App } from './app/app';
import { Builder } from './app/builder';
import { RateCards } from './app/rate-cards';
import { SavedQuotes } from './app/saved-quotes';

bootstrapApplication(App, {
  providers: [provideRouter([
    { path: 'quotations', component: Builder, title: 'New quotation · Cargo Rush' },
    { path: 'rate-cards', component: RateCards, title: 'Rate cards · Cargo Rush' },
    { path: 'saved', component: SavedQuotes, title: 'Saved quotations · Cargo Rush' },
    { path: '', redirectTo: 'quotations', pathMatch: 'full' },
    { path: '**', redirectTo: 'quotations' },
  ])],
}).catch(console.error);
