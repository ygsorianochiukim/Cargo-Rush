import { Image } from 'expo-image';
import { useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';

import { LocationPickerSheet } from '@/components/location-picker-sheet';
import { PhotoField } from '@/components/photo-field';
import { Screen } from '@/components/screen';
import { Icon } from '@/components/ui/icon';
import { Card, PrimaryButton } from '@/components/ui/primitives';
import { Brand, Hit, Radius, Spacing } from '@/constants/theme';
import type { ProofPhoto } from '@/models/delivery/delivery.model';
import { coordinateLabel, GeoPoint } from '@/models/geo/geo.model';
import { ApiRequestError } from '@/services/shared/api.service';
import { DeliveryStore, deliveryStoreService } from '@/services/trip/delivery-store.service';

export function storeTitle(store: DeliveryStore): string {
  return store.store_number ? `Store #${store.store_number}` : store.name ?? 'Unnumbered store';
}

export function StoreForm({ store, initialNumber, onCancel, onSaved }: {
  store: DeliveryStore | null;
  initialNumber: string;
  onCancel: () => void;
  onSaved: (store: DeliveryStore) => void;
}) {
  const [number, setNumber] = useState(initialNumber);
  const [name, setName] = useState('');
  const [address, setAddress] = useState('');
  const [photo, setPhoto] = useState<ProofPhoto | null>(null);
  const [pin, setPin] = useState<GeoPoint | null>(() => {
    if (store?.latitude == null || store.longitude == null) return null;
    return { lat: store.latitude, lng: store.longitude, place: store.address ?? '' };
  });
  const [mapOpen, setMapOpen] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [photoLoadFailed, setPhotoLoadFailed] = useState(false);

  const storeName = store?.store_number ? store.name : null;
  const moved = pin !== null && (pin.lat !== store?.latitude || pin.lng !== store?.longitude);
  const canSave = !saving && pin !== null && (store ? moved || photo !== null : number !== '' && photo !== null);

  async function save() {
    if (!canSave || !pin) return;
    setSaving(true);
    setError(null);

    try {
      if (store && photo) {
        onSaved(await deliveryStoreService.attachPhoto(store.id, pin, photo));
      } else if (store) {
        onSaved(await deliveryStoreService.updateLocation(store.id, pin));
      } else if (photo) {
        onSaved(await deliveryStoreService.create(number, name.trim(), address.trim(), pin, photo));
      }
    } catch (failure) {
      const fieldError = failure instanceof ApiRequestError ? Object.values(failure.fieldErrors).flat()[0] : undefined;
      setError(fieldError ?? (failure instanceof ApiRequestError ? failure.message : 'Could not save the store. Try again.'));
    } finally {
      setSaving(false);
    }
  }

  return (
    <Screen title={store ? storeTitle(store) : 'Add store'} right={
      <Pressable accessibilityRole="button" accessibilityLabel="Back to store list" onPress={onCancel} disabled={saving} style={styles.back}>
        <Icon name="chevron-left" size={16} color={Brand.blue} />
        <Text style={styles.actionText}>Stores</Text>
      </Pressable>
    }>
      {store ? (
        storeName || store.address ? (
          <Card>
            {storeName ? <Text style={styles.title}>{storeName}</Text> : null}
            {store.address ? <Text style={styles.detail}>{store.address}</Text> : null}
          </Card>
        ) : null
      ) : (
        <Card>
          <View style={styles.fields}>
            <Text style={styles.label}>Store number</Text>
            <TextInput style={styles.input} accessibilityLabel="Store number" value={number} editable={!saving}
              onChangeText={(value) => setNumber(value.replace(/[^0-9]/g, ''))} inputMode="numeric" maxLength={40} />
            <Text style={styles.label}>Store name (optional)</Text>
            <TextInput style={styles.input} accessibilityLabel="Store name" value={name} editable={!saving}
              onChangeText={setName} maxLength={120} />
            <Text style={styles.label}>Address (optional)</Text>
            <TextInput style={styles.input} accessibilityLabel="Store address" value={address} editable={!saving}
              onChangeText={setAddress} maxLength={160} />
          </View>
        </Card>
      )}

      <Card heading="Store location" icon="map-pin">
        <Text style={styles.detail}>{pin ? coordinateLabel(pin.lat, pin.lng) : 'No location pinned'}</Text>
        <Pressable accessibilityRole="button" onPress={() => setMapOpen(true)} disabled={saving} style={styles.mapButton}>
          <Icon name="map-pin" size={16} color={Brand.blue} />
          <Text style={styles.actionText}>{pin ? 'Change map pin' : 'Set map pin'}</Text>
        </Pressable>
      </Card>

      <Card heading="Store photo" icon="camera">
        {store?.has_photo ? (
          photoLoadFailed ? <Text style={styles.detail}>Could not load the store photo.</Text> : (
            <Image source={deliveryStoreService.photoSource(store.id)} cachePolicy="none" contentFit="contain"
              accessibilityLabel="Saved store photo" style={styles.preview} onError={() => setPhotoLoadFailed(true)} />
          )
        ) : (
          <PhotoField
            subject="store"
            icon="camera"
            title="Photograph the storefront"
            hint="Include the store sign or number in the frame."
            photo={photo}
            onChange={(next) => { setPhoto(next); setError(null); }}
            onError={setError}
            disabled={saving}
            previewHeight={180}
          />
        )}
      </Card>

      {error ? <Text style={styles.error} accessibilityRole="alert">{error}</Text> : null}
      <PrimaryButton label={saving ? 'Saving…' : store ? (photo ? 'Save photo and location' : 'Save location') : 'Save store'}
        icon="check" disabled={!canSave} onPress={save} />

      <LocationPickerSheet
        open={mapOpen}
        label="Store location"
        value={pin ?? { place: address || store?.address || '', lat: null, lng: null }}
        allowClear={false}
        onClose={() => setMapOpen(false)}
        onPicked={(point) => { setPin(point); setError(null); }}
      />
    </Screen>
  );
}

const styles = StyleSheet.create({
  back: { minHeight: Hit.min, flexDirection: 'row', alignItems: 'center', gap: Spacing.one },
  fields: { gap: Spacing.two },
  label: { color: Brand.ink, fontSize: 13, fontWeight: '600' },
  input: {
    minHeight: Hit.min, borderRadius: Radius.control, borderWidth: 1, borderColor: Brand.line,
    paddingHorizontal: Spacing.three, color: Brand.ink, fontSize: 15,
  },
  title: { color: Brand.ink, fontSize: 16, fontWeight: '700' },
  detail: { color: Brand.inkMuted, fontSize: 14 },
  mapButton: {
    minHeight: Hit.min, marginTop: Spacing.two, borderRadius: Radius.control, borderWidth: 1, borderColor: Brand.line,
    flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: Spacing.two,
  },
  actionText: { color: Brand.blue, fontSize: 14, fontWeight: '700' },
  preview: { width: '100%', height: 180, borderRadius: Radius.control, backgroundColor: Brand.shell },
  error: { color: Brand.red, fontSize: 14, fontWeight: '600' },
});
