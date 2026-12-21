import { Image } from 'expo-image';
import * as Location from 'expo-location';
import { useState } from 'react';
import { Platform, Pressable, StyleSheet, Text } from 'react-native';

import { PhotoField } from '@/components/photo-field';
import { Screen } from '@/components/screen';
import { Icon } from '@/components/ui/icon';
import { Card, PrimaryButton } from '@/components/ui/primitives';
import { Brand, Hit, Radius, Spacing } from '@/constants/theme';
import type { ProofPhoto } from '@/models/delivery/delivery.model';
import { coordinateLabel, GeoPoint } from '@/models/geo/geo.model';
import { ApiRequestError } from '@/services/shared/api.service';
import { DeliveryStore, deliveryStoreService } from '@/services/trip/delivery-store.service';

import { storeTitle } from './store-form';

export function BranchCapture({ store, onCancel, onSaved }: {
  store: DeliveryStore;
  onCancel: () => void;
  onSaved: (store: DeliveryStore) => void;
}) {
  const [photo, setPhoto] = useState<ProofPhoto | null>(null);
  const [pin, setPin] = useState<GeoPoint | null>(null);
  const [locating, setLocating] = useState(false);
  const [saving, setSaving] = useState(false);
  const [photoLoadFailed, setPhotoLoadFailed] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const needsPhoto = !store.has_photo;
  const needsLocation = store.latitude === null || store.longitude === null;
  const canSave = (needsPhoto || needsLocation) && (!needsPhoto || photo !== null)
    && (!needsLocation || pin !== null) && !locating && !saving;

  async function locate() {
    setLocating(true);
    setError(null);
    try {
      if (!(await Location.requestForegroundPermissionsAsync()).granted) {
        setError('Allow location access to record the branch coordinates, then try again.');
        return;
      }
      const position = Platform.OS === 'web'
        ? await new Promise<GeolocationPosition>((resolve, reject) => {
          navigator.geolocation.getCurrentPosition(resolve, reject, { enableHighAccuracy: true, maximumAge: 0, timeout: 15_000 });
        })
        : await Location.getCurrentPositionAsync({ accuracy: Location.Accuracy.High });
      setPin({ lat: position.coords.latitude, lng: position.coords.longitude, place: '' });
    } catch {
      setError('Could not read your GPS location. Try again from the storefront.');
    } finally {
      setLocating(false);
    }
  }

  function changePhoto(next: ProofPhoto | null) {
    setPhoto(next);
    setError(null);
    if (needsLocation) {
      setPin(null);
      if (next) void locate();
    }
  }

  async function save() {
    if (!canSave) return;
    setSaving(true);
    setError(null);
    try {
      onSaved(await deliveryStoreService.captureBranch(store.id, pin, photo));
    } catch (failure) {
      const fieldError = failure instanceof ApiRequestError ? Object.values(failure.fieldErrors).flat()[0] : undefined;
      setError(fieldError ?? (failure instanceof ApiRequestError ? failure.message : 'Could not save the branch. Try again.'));
    } finally {
      setSaving(false);
    }
  }

  return (
    <Screen title={storeTitle(store)} subtitle={store.store_number ? store.name ?? undefined : undefined} right={
      <Pressable accessibilityRole="button" accessibilityLabel="Back to branches" onPress={onCancel} disabled={saving} style={styles.back}>
        <Icon name="chevron-left" size={16} color={Brand.blue} />
        <Text style={styles.backText}>Branches</Text>
      </Pressable>
    }>
      <Card heading="Storefront photo" icon="camera">
        {needsPhoto ? (
          <PhotoField cameraOnly subject="branch" icon="camera" title="Photograph the storefront"
            hint="Include the store sign or number in the frame." photo={photo} onChange={changePhoto}
            onError={setError} disabled={saving || locating} previewHeight={180} />
        ) : photoLoadFailed ? <Text style={styles.detail}>A photo is on file.</Text> : (
          <Image source={deliveryStoreService.photoSource(store.id)} cachePolicy="none" contentFit="contain"
            accessibilityLabel="Saved storefront photo" style={styles.image} onError={() => setPhotoLoadFailed(true)} />
        )}
      </Card>

      <Card heading="Branch location" icon="map-pin">
        <Text accessibilityLiveRegion="polite" style={styles.detail}>
          {!needsLocation ? `Saved location · ${coordinateLabel(store.latitude!, store.longitude!)}`
            : locating ? 'Reading GPS…'
              : pin ? coordinateLabel(pin.lat, pin.lng)
                : needsPhoto && !photo ? 'GPS is captured when you take the photo.' : 'Location needed.'}
        </Text>
        {needsLocation && !pin && !locating && (!needsPhoto || photo) ? (
          <PrimaryButton label="Read GPS location" icon="map-pin" onPress={locate} disabled={saving} style={styles.gpsButton} />
        ) : null}
      </Card>

      {error ? <Text style={styles.error} accessibilityRole="alert">{error}</Text> : null}
      {(needsPhoto || needsLocation) ? (
        <PrimaryButton label={saving ? 'Saving…' : 'Save branch capture'} icon="check" disabled={!canSave} onPress={save} />
      ) : null}
    </Screen>
  );
}

const styles = StyleSheet.create({
  back: { minHeight: Hit.min, flexDirection: 'row', alignItems: 'center', gap: Spacing.one },
  backText: { color: Brand.blue, fontSize: 14, fontWeight: '700' },
  detail: { color: Brand.inkMuted, fontSize: 14 },
  image: { width: '100%', height: 180, borderRadius: Radius.control, backgroundColor: Brand.shell },
  gpsButton: { marginTop: Spacing.two },
  error: { color: Brand.red, fontSize: 14, fontWeight: '600' },
});
