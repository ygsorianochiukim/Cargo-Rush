import { useState } from 'react';
import { ActivityIndicator, Pressable, StyleSheet, Text, View } from 'react-native';

import { OdometerPhotoField } from '@/components/odometer-photo-field';
import { Icon } from '@/components/ui/icon';
import { Sheet } from '@/components/ui/sheet';
import { Brand, Hit, Radius, Spacing } from '@/constants/theme';
import { ProofPhoto } from '@/models/delivery/delivery.model';
import { Trip } from '@/models/trip/trip.model';
import { ApiRequestError } from '@/services/shared/api.service';
import { tripService } from '@/services/trip/trip.service';

export function StartTripSheet({ trip, onClose, onStarted }: { trip: Trip; onClose: () => void; onStarted: () => void }) {
  const [photo, setPhoto] = useState<ProofPhoto | null>(null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function start() {
    if (!photo || saving) return;
    setSaving(true);
    setError(null);
    try {
      await tripService.start(trip.id, photo);
      onStarted();
    } catch (cause) {
      setError(cause instanceof ApiRequestError
        ? cause.fieldErrors.odometer_photo?.[0] ?? cause.message
        : 'Could not start this trip. Try again.');
      setSaving(false);
    }
  }

  return (
    <Sheet
      open
      title="Start trip"
      subtitle={`${trip.reference} · ${trip.origin} → ${trip.destination}`}
      icon="route"
      onClose={() => { if (!saving) onClose(); }}
      footer={
        <>
          {error ? <Text style={styles.error} accessibilityRole="alert" accessibilityLiveRegion="polite">{error}</Text> : null}
          <Pressable
            accessibilityRole="button"
            accessibilityState={{ busy: saving }}
            disabled={!photo || saving}
            onPress={start}
            style={({ pressed }) => [styles.button, !photo && styles.disabled, pressed && styles.pressed]}>
            {saving ? <ActivityIndicator size="small" color={Brand.surface} /> : null}
            <Text style={[styles.buttonText, !photo && styles.disabledText]}>{saving ? 'Reading odometer…' : 'Read odometer & start'}</Text>
          </Pressable>
        </>
      }>
      <View style={styles.body}>
        <View style={styles.heading}>
          <Icon name="gauge" color={Brand.blue} size={17} />
          <Text style={styles.label}>Starting odometer</Text>
        </View>
        <OdometerPhotoField
          photo={photo}
          disabled={saving}
          onError={setError}
          onChange={(value) => { setPhoto(value); setError(null); }}
        />
      </View>
    </Sheet>
  );
}

const styles = StyleSheet.create({
  body: { gap: Spacing.two },
  heading: { flexDirection: 'row', alignItems: 'center', gap: Spacing.two },
  label: { color: Brand.ink, fontWeight: '700', fontSize: 15 },
  button: { minHeight: Hit.min + Spacing.two, flexDirection: 'row', gap: Spacing.two, alignItems: 'center', justifyContent: 'center', borderRadius: Radius.card, backgroundColor: Brand.blue },
  disabled: { backgroundColor: Brand.line },
  disabledText: { color: Brand.inkMuted },
  pressed: { backgroundColor: Brand.blueHover },
  buttonText: { color: Brand.surface, fontSize: 15, fontWeight: '700' },
  error: { color: Brand.red, fontSize: 13, backgroundColor: Brand.redBg, padding: Spacing.two, borderRadius: Radius.control },
});
