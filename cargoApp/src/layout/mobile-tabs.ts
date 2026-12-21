import { createContext } from 'react';

type MobileTab = {
  name: string;
  icon: string;
  label: string;
  badge?: number | null;
};

export const MobileTabs = createContext<readonly MobileTab[]>([]);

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
