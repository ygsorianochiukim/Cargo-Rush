import { createContext } from 'react';

export type MobileTab = {
  key: string;
  name: string;
  icon: string;
  label: string;
  badge?: number | null;
};

export const MobileTabs = createContext<readonly MobileTab[]>([]);

const sections = [
  { title: 'Workspace', keys: ['home', 'dashboard', 'driver-trips'] },
  { title: 'Compensation', keys: ['payslip', 'pay-history', 'cash-advances', 'loans'] },
  { title: 'Resources', keys: ['stores'] },
  { title: 'Coop', keys: ['emart'] },
  { title: 'Shareholders', keys: ['shareholders'] },
  { title: 'Billing', keys: ['invoices', 'wallet'] },
];

export function menuSections(tabs: readonly MobileTab[]) {
  const groups = sections.map(({ title, keys }) => ({
    title,
    tabs: keys.flatMap(key => tabs.filter(tab => tab.key === key)),
  }));
  const operations = tabs.filter(tab => tab.key !== 'account' && !sections.some(section => section.keys.includes(tab.key)));
  return [...groups, { title: 'Operations', tabs: operations }].filter(group => group.tabs.length > 0);
}

// Pay history stays in the menu. Cash advance takes the Loans shortcut.
function shortcutTabs(tabs: readonly MobileTab[]) {
  const shortcuts = tabs.filter(tab => tab.key !== 'pay-history' && tab.key !== 'account');
  const advance = shortcuts.find(tab => tab.key === 'cash-advances');
  if (!advance || !shortcuts.some(tab => tab.key === 'loans')) return shortcuts;
  return shortcuts.filter(tab => tab !== advance).map(tab => tab.key === 'loans' ? advance : tab);
}

export function bottomLinks(tabs: readonly MobileTab[]) {
  const others = shortcutTabs(tabs).filter(tab => tab.name !== 'index');
  const home = tabs.filter(tab => tab.name === 'index').map(tab => ({ ...tab, label: 'Home', icon: 'home' }));
  const shortcuts = ['driver-trips', 'payslip', 'cash-advances'].flatMap(key => others.filter(tab => tab.key === key));
  const portals = others.filter(tab => tab.key === 'emart' || tab.key === 'shareholders');
  return [...new Set([...home, ...shortcuts, ...portals, ...others])].slice(0, 4);
}

export function quickLinks(tabs: readonly MobileTab[]) {
  return shortcutTabs(tabs).filter(tab => tab.name !== 'index').slice(0, 3);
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
