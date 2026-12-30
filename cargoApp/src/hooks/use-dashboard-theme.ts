import { createContext, useContext, useEffect, useRef, useState } from 'react';
import { Platform } from 'react-native';
import * as SecureStore from 'expo-secure-store';

import { Brand, DashboardDark, DashboardLight, DashboardPalette } from '@/constants/theme';

const preference = 'dashboard-appearance';
const standard: DashboardPalette = { ...DashboardLight, ...Brand };

export const DashboardTheme = createContext({
  palette: standard,
  dark: false,
  toggle: undefined as (() => void) | undefined,
});

export function useDashboardAppearance(enabled: boolean) {
  const [dark, setDark] = useState(false);
  const changed = useRef(false);
  useEffect(() => {
    let active = true;
    async function restore() {
      const saved = Platform.OS === 'web' ? globalThis.localStorage?.getItem(preference)
        : await SecureStore.getItemAsync(preference);
      if (active && !changed.current) setDark(saved === 'dark');
    }
    restore().catch(() => undefined);
    return () => { active = false; };
  }, []);

  function toggle() {
    changed.current = true;
    setDark(!dark);
    const value = dark ? 'light' : 'dark';
    if (Platform.OS !== 'web') {
      SecureStore.setItemAsync(preference, value).catch(() => undefined);
    } else {
      try { globalThis.localStorage?.setItem(preference, value); } catch { /* Session only. */ }
    }
  }

  return { palette: enabled ? (dark ? DashboardDark : DashboardLight) : standard,
    dark: enabled && dark, toggle: enabled ? toggle : undefined };
}

export function dashboardStyles<T>(create: (palette: DashboardPalette) => T) {
  const normal = create(standard);
  const light = create(DashboardLight);
  const dark = create(DashboardDark);
  return function useStyles() {
    const { palette } = useContext(DashboardTheme);
    return palette === standard ? normal : palette === DashboardDark ? dark : light;
  };
}
