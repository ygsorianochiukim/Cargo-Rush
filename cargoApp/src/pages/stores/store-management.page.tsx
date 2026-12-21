import { useEffect, useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';

import { Screen } from '@/components/screen';
import { Icon } from '@/components/ui/icon';
import { Card, EmptyState, ErrorState, PrimaryButton, SkeletonRows } from '@/components/ui/primitives';
import { Brand, Hit, Radius, Spacing } from '@/constants/theme';
import { useApi } from '@/hooks/use-api';
import { useRefreshOnFocus } from '@/hooks/use-refresh-on-focus';
import { DeliveryStore, deliveryStoreService, STORE_PAGE_SIZE } from '@/services/trip/delivery-store.service';

import { StoreForm, storeTitle } from './store-form';
import { BranchCapture } from './branch-capture';

export function StoreManagementPage({ captureOnly = false }: { captureOnly?: boolean }) {
  const [search, setSearch] = useState('');
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [editor, setEditor] = useState<{ store: DeliveryStore | null } | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const { data, loading, error, reload } = useApi(() => deliveryStoreService.list(query, page), [query, page]);
  useRefreshOnFocus(reload);

  useEffect(() => {
    if (search === query) return;
    const timer = setTimeout(() => {
      setQuery(search);
      setPage(1);
    }, 250);
    return () => clearTimeout(timer);
  }, [search, query]);

  if (editor) {
    const onSaved = (store: DeliveryStore) => {
      if (!editor.store && store.store_number) {
        setSearch(store.store_number);
        setQuery(store.store_number);
        setPage(1);
      }
      setNotice(`${storeTitle(store)} saved.`);
      setEditor(null);
      reload();
    };

    if (captureOnly && editor.store) {
      return <BranchCapture store={editor.store} onCancel={() => setEditor(null)} onSaved={onSaved} />;
    }

    return (
      <StoreForm
        store={editor.store}
        initialNumber={search}
        onCancel={() => setEditor(null)}
        onSaved={onSaved}
      />
    );
  }

  const rows = data?.stores ?? [];
  const pages = Math.max(1, Math.ceil((data?.total ?? 0) / STORE_PAGE_SIZE));

  return (
    <Screen title={captureOnly ? 'Branch capture' : 'Store management'} onRefresh={reload}>
      {!captureOnly ? <PrimaryButton label="Add store" icon="plus" onPress={() => {
        setNotice(null);
        setEditor({ store: null });
      }} /> : null}
      {notice ? <Text style={styles.notice} accessibilityLiveRegion="polite">{notice}</Text> : null}
      <View style={styles.search}>
        <Icon name="search" size={17} color={Brand.inkMuted} />
        <TextInput
          value={search}
          onChangeText={(value) => setSearch(value.replace(/[^0-9]/g, ''))}
          accessibilityLabel="Search by store number"
          placeholder="Search by store number"
          placeholderTextColor={Brand.inkMuted}
          inputMode="numeric"
          maxLength={40}
          style={styles.searchInput}
        />
        {search ? (
          <Pressable accessibilityRole="button" accessibilityLabel="Clear store search" style={styles.clear} onPress={() => setSearch('')}>
            <Icon name="close" size={16} />
          </Pressable>
        ) : null}
      </View>

      {loading || search !== query ? (
        <Card><SkeletonRows /></Card>
      ) : error ? (
        <Card><ErrorState message={error.message} onRetry={reload} /></Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState icon="map-pin" title={query ? 'No matching stores' : 'No stores yet'}
          body={captureOnly
            ? (query ? 'Check the store number and try again.' : 'Active branches will appear here.')
            : (query ? 'Check the store number or add a new store.' : 'Add a store to record its photo and location.')} /></Card>
      ) : (
        <Card padded={false}>
          {rows.map((store) => {
            const title = storeTitle(store);
            const pinned = store.latitude !== null && store.longitude !== null;
            return (
              <Pressable
                key={store.id}
                accessibilityRole="button"
                onPress={() => {
                  setNotice(null);
                  setEditor({ store });
                }}
                style={({ pressed }) => [styles.row, pressed && styles.pressed]}>
                <Icon name="map-pin" size={18} color={pinned ? Brand.blue : Brand.inkMuted} />
                <View style={styles.rowContent}>
                  <Text style={styles.title}>{title}{store.store_number && store.name ? ` · ${store.name}` : ''}</Text>
                  <Text style={styles.detail}>
                    {pinned ? 'Location recorded' : 'Location needed'} · {store.has_photo ? 'Photo saved' : 'Photo needed'}
                    {store.status === 'inactive' ? ' · Inactive' : ''}
                  </Text>
                </View>
                <Icon name="chevron-right" size={16} color={Brand.inkMuted} />
              </Pressable>
            );
          })}
        </Card>
      )}

      {!loading && !error && search === query && pages > 1 ? (
        <View style={styles.pagination}>
          <PrimaryButton label="Previous" icon="chevron-left" disabled={page <= 1} onPress={() => setPage(page - 1)} />
          <Text style={styles.detail}>{page} / {pages}</Text>
          <PrimaryButton label="Next" icon="chevron-right" disabled={page >= pages} onPress={() => setPage(page + 1)} />
        </View>
      ) : null}
    </Screen>
  );
}

const styles = StyleSheet.create({
  search: {
    minHeight: Hit.min, flexDirection: 'row', alignItems: 'center', gap: Spacing.two,
    backgroundColor: Brand.surface, paddingLeft: Spacing.three,
    borderRadius: Radius.control, borderWidth: 1, borderColor: Brand.line,
  },
  searchInput: { flex: 1, minHeight: Hit.min, paddingRight: Spacing.two, color: Brand.ink, fontSize: 15 },
  clear: { minHeight: Hit.min, minWidth: Hit.min, alignItems: 'center', justifyContent: 'center' },
  row: {
    minHeight: Hit.rowTwoLine, padding: Spacing.three, gap: Spacing.two,
    flexDirection: 'row', alignItems: 'center', borderBottomWidth: StyleSheet.hairlineWidth, borderColor: Brand.line,
  },
  rowContent: { flex: 1, gap: Spacing.one },
  pressed: { backgroundColor: Brand.tint },
  title: { color: Brand.ink, fontSize: 15, fontWeight: '700' },
  detail: { color: Brand.inkMuted, fontSize: 13 },
  notice: { color: Brand.success, fontSize: 14, fontWeight: '600' },
  pagination: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: Spacing.two },
});
