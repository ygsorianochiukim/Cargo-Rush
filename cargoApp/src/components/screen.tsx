import { DashboardTheme } from '@/hooks/use-dashboard-theme';
import Svg, { Path } from 'react-native-svg';
import { useRoute } from 'expo-router';
import { NavigationLink } from './navigation-link';
import { ReactNode, useContext, useState } from 'react';
import { Pressable, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { menuSections, MobileTabs, quickLinks, tabTone } from '@/layout/mobile-tabs';
import { useSession } from '@/services/identity/session';
import { FleetIllustration } from './ui/fleet-art';
import { NavigationMenu } from './navigation-menu';
import { Icon } from './ui/icon';
import { Wordmark } from './ui/wordmark';
import { fmt } from '@/constants/format';
import { Brand, MaxContentWidth, Spacing } from '@/constants/theme';

export function Screen({
  title,
  subtitle,
  brand = false,
  right,
  onRefresh,
  children,
}: {
  title: string;
  subtitle?: string;
  /** Home screen shows the lockup instead of a text title. */
  brand?: boolean;
  right?: ReactNode;
  /**
   * Pull down to refresh. The screen's own fetches decide what that means;
   * the spinner shows for a moment so the pull visibly did something.
   */
  onRefresh?: () => void;
  children?: ReactNode;
}) {
  const { palette, dark, toggle } = useContext(DashboardTheme);
  const { me } = useSession();
  const route = useRoute().name;
  const home = route === 'index';
  const firstName = fmt.profileName(me?.name).split(/\s+/)[0];
  const tabs = useContext(MobileTabs);
  const shortcuts = quickLinks(tabs);
  const tone = tabTone(route, tabs);
  const section = menuSections(tabs).find(group => group.tabs.some(tab => tab.name === route))?.title;
  const insets = useSafeAreaInsets();
  const [refreshing, setRefreshing] = useState(false);

  const pull = () => {
    if (!onRefresh) return;

    setRefreshing(true);
    onRefresh();
    setTimeout(() => setRefreshing(false), 700);
  };

  return (
    <View style={[styles.root, dark && { backgroundColor: palette.tint }]}>
      <View style={[styles.header, !home && { backgroundColor: tone.backgroundColor }, { paddingTop: insets.top + 10 }]}>
        <NavigationMenu route={route} color={home ? palette.ink : tone.color} />
        {home ? (
          <Wordmark size={toggle ? 15 : 18} tagline={false} style={styles.flex} />
        ) : <>
          <View pointerEvents="none" style={styles.stripe} />
          <View pointerEvents="none" style={[styles.stripe, styles.thinStripe]} />
          <View style={styles.flex}>
            {section && <Text style={[styles.kicker, { color: tone.color }]}>{section}</Text>}
            <Text accessibilityRole="header" style={[styles.title, { color: tone.color }]}>{title}</Text>
            {subtitle ? <Text style={[styles.subtitle, { color: tone.color }]}>{subtitle}</Text> : null}
          </View>
        </>}
        {toggle && (
          <Pressable accessibilityRole="switch" accessibilityState={{ checked: dark }} accessibilityLabel="Dark mode"
            style={styles.toggle} onPress={toggle}>
            <Svg width={21} height={21} viewBox="0 0 24 24" fill="none">
              <Path d={dark
                ? 'M12 8a4 4 0 1 0 0 8a4 4 0 1 0 0-8 M12 2v2m0 16v2M2 12h2m16 0h2M5 5l1.5 1.5m11 11L19 19M5 19l1.5-1.5m11-11L19 5'
                : 'M21 13A9 9 0 0 1 11 3a9 9 0 1 0 10 10Z'}
                stroke={home ? palette.ink : tone.color} strokeWidth={1.8} strokeLinecap="round" />
            </Svg>
          </Pressable>
        )}
        {right ? <View style={styles.headerRight}>{right}</View> : null}
      </View>

      <ScrollView
        style={styles.scroll}
        contentContainerStyle={[
          styles.content,
          { paddingBottom: Spacing.five },
        ]}
        showsVerticalScrollIndicator={false}
        refreshControl={
          onRefresh ? (
            <RefreshControl refreshing={refreshing} onRefresh={pull} tintColor={Brand.blue} colors={[Brand.blue]} />
          ) : undefined
        }>
        {home && <>
          <View style={[styles.hero, { backgroundColor: palette.surface }]}>
            <View style={styles.mint} />
            <View style={styles.truck}><FleetIllustration /></View>
            <View style={styles.heroCopy}>
              {firstName ? (
                <View accessible accessibilityRole="header" accessibilityLabel={`Welcome back, ${firstName}!`}>
                  <Text style={[styles.greeting, { color: palette.ink }]}>Welcome back,</Text>
                  <Text numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.65}
                    style={[styles.welcome, firstName.length > 7 && styles.longName, { color: palette.ink }]}>{firstName}!</Text>
                </View>
              ) : (
                <Text accessibilityRole="header" style={[styles.welcome, { color: palette.ink }]}>Welcome back!</Text>
              )}
              <Text style={[styles.detail, { color: palette.blue }]}>{me?.vehicle_plate || me?.customer_name || me?.company_name || 'Cargo Rush'}</Text>
            </View>
          </View>
          {shortcuts.length > 0 && <View style={styles.quick}>
            <Text style={[styles.section, { color: palette.ink }]}>Quick access</Text>
            <View style={styles.row}>
              {shortcuts.map(tab => {
                const { color, backgroundColor } = tabTone(tab.name, tabs);
                return <NavigationLink key={tab.name} name={tab.name} accessibilityRole="button"
                  style={[styles.tile, { backgroundColor }]}>
                  <View style={styles.bubble} />
                  <Icon name={tab.icon} size={23} color={color} />
                  <Text style={[styles.link, { color }]}>{tab.name === 'request' ? 'Request a pickup' : tab.label}{tab.badge ? ' · ' + tab.badge : ''}</Text>
                </NavigationLink>;
              })}
            </View>
          </View>}
          {!brand && <Text accessibilityRole="header" style={[styles.section, { color: palette.ink }]}>{title}</Text>}
        </>}
        {children}
      </ScrollView>
    </View>
  );
}

const styles = StyleSheet.create({
  toggle: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },
  root: { flex: 1, backgroundColor: '#f8f8fc' },
  flex: { flex: 1, minWidth: 0 },
  header: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingHorizontal: 16, paddingBottom: 16,
    borderBottomRightRadius: 26, overflow: 'hidden' },
  stripe: { position: 'absolute', right: 30, top: -80, bottom: -80, width: 44, transform: [{ rotate: '28deg' }], backgroundColor: '#ffffff12' },
  thinStripe: { right: 5, width: 8, backgroundColor: '#ffffff28' },
  headerRight: { flexDirection: 'row', alignItems: 'center', backgroundColor: Brand.surface, borderRadius: 16, gap: 8 },
  kicker: { fontSize: 10, fontWeight: '700', letterSpacing: 1.1, textTransform: 'uppercase', marginBottom: 2 },
  title: { fontSize: 28, fontWeight: '800', letterSpacing: -0.8 },
  subtitle: { marginTop: 3, fontSize: 13 },
  scroll: { flex: 1 },
  content: { width: '100%', maxWidth: MaxContentWidth, alignSelf: 'center', paddingHorizontal: 18, paddingTop: 16, gap: 18 },
  hero: { minHeight: 152, borderRadius: 18, backgroundColor: Brand.surface, overflow: 'hidden',
    justifyContent: 'center', boxShadow: '0 4px 12px rgba(59,47,119,0.09)' },
  mint: { position: 'absolute', width: '62%', aspectRatio: 1, borderRadius: 400, backgroundColor: '#aff2d9', right: '-17%', top: -40 },
  truck: { position: 'absolute', width: '52%', maxWidth: 320, right: 0, aspectRatio: 360 / 136 },
  heroCopy: { width: '48%', paddingVertical: 20, paddingLeft: 18, gap: 10 },
  greeting: { fontSize: 16, fontWeight: '500', letterSpacing: -0.3 },
  welcome: { fontSize: 26, fontWeight: '700', letterSpacing: -0.6, color: '#1f2037' },
  longName: { fontSize: 20 },
  detail: { fontSize: 14, fontWeight: '600', color: Brand.blue },
  quick: { gap: 12 },
  section: { fontSize: 19, fontWeight: '600', color: '#1f2037' },
  row: { flexDirection: 'row', gap: 10 },
  tile: { flex: 1, minHeight: 98, padding: 12, gap: 12, justifyContent: 'space-between', overflow: 'hidden',
    borderRadius: 16, boxShadow: '0 4px 9px rgba(59,47,119,0.12)' },
  bubble: { position: 'absolute', right: -24, top: -27, width: 86, height: 86, borderRadius: 43, backgroundColor: '#ffffff22' },
  link: { fontSize: 14, fontWeight: '700' },
});
