import { createContext } from 'react';

type MobileTab = {
  key: string;
  name: string;
  icon: string;
  label: string;
  badge?: number | null;
};

export const MobileTabs = createContext<readonly MobileTab[]>([]);

const sections = [
  { title: 'Workspace', keys: ['account', 'home', 'dashboard', 'more'] },
  { title: 'Salary & loans', keys: ['payslip', 'pay-history', 'loans', 'cash-advances'] },
  { title: 'Coop', keys: ['emart'] },
  { title: 'Shareholders', keys: ['shareholders'] },
  { title: 'Billing', keys: ['invoices', 'wallet'] },
];

export function menuSections(tabs: readonly MobileTab[]) {
  const groups = sections.map(({ title, keys }) => ({
    title,
    tabs: tabs.filter(tab => keys.includes(tab.key)),
  }));
  const operations = tabs.filter(tab => !sections.some(section => section.keys.includes(tab.key)));
  return [...groups, { title: 'Operations', tabs: operations }].filter(group => group.tabs.length > 0);
}

export function bottomLinks(tabs: readonly MobileTab[]) {
  const others = tabs.filter(tab => tab.name !== 'index' && tab.key !== 'account');
  const home = tabs.filter(tab => tab.name === 'index').map(tab => ({ ...tab, label: 'Home', icon: 'home' }));
  const shortcuts = others.filter(tab => tab.key === 'payslip' || tab.key === 'driver-trips');
  const portals = others.filter(tab => tab.key === 'emart' || tab.key === 'shareholders');
  return [...new Set([...home, ...shortcuts, ...portals, ...others])].slice(0, shortcuts.length ? 5 : 4);
}

export function quickLinks(tabs: readonly MobileTab[]) {
  return tabs.filter(tab => tab.name !== 'index' && tab.name !== 'more').slice(0, 3);
}

export function tabTone(name: string, tabs: readonly MobileTab[]) {
  const position = quickLinks(tabs).findIndex(tab => tab.name === name);
  if (position === 0) {
    return { backgroundColor: '#ffb535', color: '#492800', darkText: true };
  }
  if (position === 1) {
    return { backgroundColor: '#007f61', color: '#fff', darkText: false };
  }
  return { backgroundColor: name === 'more' ? '#5946ac' : '#146ac1', color: '#fff', darkText: false };
}
