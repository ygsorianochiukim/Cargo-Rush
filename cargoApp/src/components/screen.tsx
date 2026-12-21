import { useRoute } from 'expo-router';
import { TabTrigger } from 'expo-router/ui';
import { ReactNode, useContext, useState } from 'react';
import { RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { MobileTabs, quickLinks, tabTone } from '@/layout/mobile-tabs';
import { useSession } from '@/services/identity/session';
import { FleetIllustration } from './ui/fleet-art';
import { Icon } from './ui/icon';
import { Wordmark } from './ui/wordmark';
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
  children: ReactNode;
}) {
  const { me } = useSession();
  const route = useRoute().name;
  const home = route === 'index';
  const tabs = useContext(MobileTabs);
  const shortcuts = quickLinks(tabs);
  const tone = tabTone(route, tabs);
  const initials = me?.name.trim().split(/\s+/).slice(0, 2).map(part => part[0]).join('').toUpperCase();
  const insets = useSafeAreaInsets();
  const [refreshing, setRefreshing] = useState(false);

  const pull = () => {
    if (!onRefresh) return;

    setRefreshing(true);
    onRefresh();
    setTimeout(() => setRefreshing(false), 700);
  };

  return (
    <View style={styles.root}>
      <View style={[styles.header, !home && { backgroundColor: tone.backgroundColor }, { paddingTop: insets.top + 10 }]}>
        {home ? <>
          <View style={styles.avatar}><Text style={styles.initials}>{initials}</Text></View>
          <View style={styles.flex}>
            <Text style={styles.name} numberOfLines={1}>{me?.name}</Text>
            <Text style={styles.role} numberOfLines={1}>{me?.role_label || me?.company_name}</Text>
          </View>
          <Wordmark variant="mark" size={19} />
        </> : <>
          <View style={styles.circle} />
          <TabTrigger name="index" accessibilityRole="button" accessibilityLabel="Back to home" style={styles.back}>
            <Icon name="chevron-left" color={tone.color} size={24} />
          </TabTrigger>
          <View style={styles.flex}>
            <Text accessibilityRole="header" style={[styles.title, { color: tone.color }]}>{title}</Text>
            {subtitle ? <Text style={[styles.subtitle, { color: tone.color }]}>{subtitle}</Text> : null}
          </View>
          {!right && <Icon name={tabs.find(tab => tab.name === route)?.icon ?? 'dashboard'} color={tone.color} size={23} />}
        </>}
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
          <View style={styles.hero}>
            <View style={styles.mint} />
            <View style={styles.truck}><FleetIllustration /></View>
            <View style={styles.heroCopy}>
              <Text accessibilityRole="header" style={styles.welcome}>Welcome back!</Text>
              <Text style={styles.detail}>{me?.vehicle_plate || me?.customer_name || me?.company_name || 'Cargo Rush'}</Text>
            </View>
          </View>
          {shortcuts.length > 0 && <View style={styles.quick}>
            <Text style={styles.section}>Quick access</Text>
            <View style={styles.row}>
              {shortcuts.map(tab => {
                const { color, backgroundColor } = tabTone(tab.name, tabs);
                return <TabTrigger key={tab.name} name={tab.name} accessibilityRole="button"
                  style={[styles.tile, { backgroundColor }]}>
                  <View style={styles.bubble} />
                  <Icon name={tab.icon} size={23} color={color} />
                  <Text style={[styles.link, { color }]}>{tab.name === 'request' ? 'Request a pickup' : tab.label}{tab.badge ? ' · ' + tab.badge : ''}</Text>
                </TabTrigger>;
              })}
            </View>
          </View>}
          {!brand && <Text accessibilityRole="header" style={styles.section}>{title}</Text>}
        </>}
        {children}
      </ScrollView>
    </View>
  );
}

const styles = StyleSheet.create({
  root: { flex: 1, backgroundColor: '#f8f8fc' },
  flex: { flex: 1, minWidth: 0 },
  header: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingHorizontal: 18, paddingBottom: 14,
    borderBottomLeftRadius: 28, borderBottomRightRadius: 28, overflow: 'hidden' },
  avatar: { width: 46, height: 46, borderRadius: 23, backgroundColor: '#e4ddff', justifyContent: 'center', alignItems: 'center' },
  initials: { fontSize: 17, fontWeight: '700', color: '#5946ac' },
  name: { fontSize: 16, fontWeight: '600', color: Brand.ink },
  role: { color: Brand.inkMuted, fontSize: 13, marginTop: 3 },
  circle: { position: 'absolute', right: -48, top: -54, width: 170, height: 170, borderRadius: 85, backgroundColor: '#ffffff19' },
  back: { marginLeft: -10, width: 44, minHeight: 44, alignItems: 'center', justifyContent: 'center' },
  headerRight: { flexDirection: 'row', alignItems: 'center', backgroundColor: Brand.surface, borderRadius: 16, gap: 8 },
  title: { fontSize: 23, fontWeight: '700' },
  subtitle: { marginTop: 3, fontSize: 13 },
  scroll: { flex: 1 },
  content: { width: '100%', maxWidth: MaxContentWidth, alignSelf: 'center', paddingHorizontal: 18, paddingTop: 16, gap: 18 },
  hero: { minHeight: 152, borderRadius: 18, backgroundColor: Brand.surface, overflow: 'hidden',
    justifyContent: 'center', boxShadow: '0 4px 12px rgba(59,47,119,0.09)' },
  mint: { position: 'absolute', width: '62%', aspectRatio: 1, borderRadius: 400, backgroundColor: '#aff2d9', right: '-17%', top: -40 },
  truck: { position: 'absolute', width: '55%', maxWidth: 320, right: 0, aspectRatio: 360 / 136 },
  heroCopy: { width: '48%', paddingVertical: 20, paddingLeft: 18, gap: 10 },
  welcome: { fontSize: 26, fontWeight: '700', letterSpacing: -0.6, color: '#1f2037' },
  detail: { fontSize: 14, fontWeight: '600', color: Brand.blue },
  quick: { gap: 12 },
  section: { fontSize: 19, fontWeight: '600', color: '#1f2037' },
  row: { flexDirection: 'row', gap: 10 },
  tile: { flex: 1, minHeight: 98, padding: 12, gap: 12, justifyContent: 'space-between', overflow: 'hidden',
    borderRadius: 16, boxShadow: '0 4px 9px rgba(59,47,119,0.12)' },
  bubble: { position: 'absolute', right: -24, top: -27, width: 86, height: 86, borderRadius: 43, backgroundColor: '#ffffff22' },
  link: { fontSize: 14, fontWeight: '700' },
});
