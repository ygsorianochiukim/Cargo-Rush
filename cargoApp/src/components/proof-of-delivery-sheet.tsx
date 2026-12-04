import { Image } from 'expo-image';
import * as ImagePicker from 'expo-image-picker';
import { useState } from 'react';
import { ActivityIndicator, Pressable, ScrollView, StyleSheet, Text, TextInput, View, useWindowDimensions } from 'react-native';

import { ProofOfDelivery, ProofPhoto } from '@/models/delivery/delivery.model';
import { ApiRequestError } from '@/services/shared/api.service';
import { OdometerPhotoField } from '@/components/odometer-photo-field';
import { Icon } from '@/components/ui/icon';
import { Sheet } from '@/components/ui/sheet';
import { fmt } from '@/constants/format';
import { Brand, Hit, Radius, Spacing } from '@/constants/theme';

export function ProofOfDeliverySheet({
  open,
  onClose,
  onDelivered,
  reference,
  destination,
  deliver,
  endingOdometer,
  late = false,
  initialReceiver = '',
}: {
  open: boolean;
  onClose: () => void;
  /** Called after the API confirms, so the caller can refetch the trip. */
  onDelivered: () => void;
  reference: string;
  destination: string;
  deliver?: (proof: ProofOfDelivery) => Promise<unknown>;
  endingOdometer?: {
    startKm?: number | null;
    deliver: (proof: ProofOfDelivery, photo: ProofPhoto) => Promise<unknown>;
  };
  /**
   * Sending the photograph for a run already handed over.
   *
   * The same two fields, because the API takes the same proof — but the
   * photograph is now the whole point, so it is required, and the name comes
   * pre-filled from the hand-off rather than asked for twice. The wording says
   * what the button does: it closes nothing, it only files the picture.
   */
  late?: boolean;
  /** Who signed at the hand-off, when this is the late photograph. */
  initialReceiver?: string;
}) {
  const [receiver, setReceiver] = useState(initialReceiver);
  const [photo, setPhoto] = useState<ProofPhoto | null>(null);
  const [odometerPhoto, setOdometerPhoto] = useState<ProofPhoto | null>(null);
  const [showLoadPhoto, setShowLoadPhoto] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const { height } = useWindowDimensions();

  // The hooks own the permission state, so the screen can say what is wrong
  // instead of a picker silently returning nothing.
  const [cameraPermission, requestCamera] = ImagePicker.useCameraPermissions();
  const [libraryPermission, requestLibrary] = ImagePicker.useMediaLibraryPermissions();

  const trimmedName = receiver.trim();

  const close = () => {
    if (saving) return;
    setReceiver(initialReceiver);
    setPhoto(null);
    setOdometerPhoto(null);
    setShowLoadPhoto(false);
    setError(null);
    onClose();
  };

  /**
   * Turn a picked asset into the shape `FormData` wants.
   *
   * React Native has no `File`, so the multipart part is a URI plus a name and
   * a type. Both fall back: an asset from the camera often has no filename,
   * and a missing MIME type would make the API reject a perfectly good JPEG.
   */
  const take = (result: ImagePicker.ImagePickerResult) => {
    const asset = result.canceled ? null : result.assets?.[0];

    if (!asset) return;

    setPhoto({
      uri: asset.uri,
      name: asset.fileName ?? `pod-${reference}.jpg`,
      type: asset.mimeType ?? 'image/jpeg',
    });
    setError(null);
  };

  const shoot = async () => {
    const granted = cameraPermission?.granted ?? (await requestCamera()).granted;

    if (!granted) {
      setError('Allow camera access to photograph the load, or pick from the gallery instead.');

      return;
    }

    // Compressed on the way out: a full-resolution phone photo is several
    // megabytes over whatever signal a loading bay has, and the office is
    // reading it to see that the load arrived, not to zoom in on a label.
    take(await ImagePicker.launchCameraAsync({ mediaTypes: 'images', quality: 0.6 }));
  };

  const pick = async () => {
    const granted = libraryPermission?.granted ?? (await requestLibrary()).granted;

    if (!granted) {
      setError('Allow photo access to attach a picture, or use the camera instead.');

      return;
    }

    take(await ImagePicker.launchImageLibraryAsync({ mediaTypes: 'images', quality: 0.6 }));
  };

  const submit = async () => {
    if (saving || (endingOdometer && !odometerPhoto)) return;
    // Checked here as well as by the API so the driver is told before the
    // request goes out — a cab is the wrong place to wait on a round trip to
    // learn a field was blank.
    if (trimmedName === '') {
      setError('Enter the name of whoever received the load.');

      return;
    }

    if (late && !photo) {
      setError('Take or choose the photo to send.');

      return;
    }

    setSaving(true);
    setError(null);

    const proof = { receiver_name: trimmedName, photo };
    try {
      if (endingOdometer && odometerPhoto) {
        await endingOdometer.deliver(proof, odometerPhoto);
      } else if (deliver) {
        await deliver(proof);
      } else {
        return;
      }
      setReceiver(initialReceiver);
      setPhoto(null);
      setOdometerPhoto(null);
      setShowLoadPhoto(false);
      onDelivered();
      onClose();
    } catch (e) {
      setError(e instanceof ApiRequestError
        ? (e.fieldErrors.end_odometer_photo?.[0] ?? e.fieldErrors.receiver_name?.[0] ?? e.fieldErrors.photo?.[0] ?? e.message)
        : 'Could not save the delivery. Try again.');
    } finally {
      setSaving(false);
    }
  };

  const missingDetail = endingOdometer ? !odometerPhoto || !trimmedName : late && !photo;
  const confirmDisabled = saving || missingDetail;
  const loadPhotoExpanded = !endingOdometer || showLoadPhoto;

  return (
    <Sheet
      open={open}
      onClose={close}
      title={late ? 'Add delivery photo' : 'Complete delivery'}
      subtitle={`${reference} · ${destination}`}
      icon="check"
      footer={
        <>
          {error ? (
            <Text style={styles.error} accessibilityRole="alert" accessibilityLiveRegion="polite">
              {error}
            </Text>
          ) : null}
          <Pressable
            accessibilityRole="button"
            accessibilityLabel={late ? 'Send photo' : 'Confirm delivery'}
            accessibilityState={{ busy: saving }}
            disabled={confirmDisabled}
            onPress={submit}
            style={({ pressed }) => [styles.save, missingDetail && styles.saveDisabled, pressed && styles.pressed]}>
            {saving ? <ActivityIndicator size="small" color={Brand.surface} /> : null}
            <Text style={[styles.saveText, missingDetail && styles.saveDisabledText]}>
              {saving ? (endingOdometer ? 'Reading odometer…' : 'Sending…') : late ? 'Send photo' : 'Confirm delivery'}
            </Text>
          </Pressable>
        </>
      }>
      <ScrollView style={{ maxHeight: Math.min(430, height * 0.6) }} contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
        {endingOdometer ? (
          <View style={styles.ending}>
            <View style={styles.sectionHeading}>
              <Text style={styles.label}>Ending odometer</Text>
              <Text style={styles.optional}>Required</Text>
            </View>
            {endingOdometer.startKm != null ? (
              <View style={styles.startReading}>
                <Text style={styles.hintText}>Starting odometer</Text>
                <Text style={styles.reading}>{fmt.km(endingOdometer.startKm)}</Text>
              </View>
            ) : null}
            <OdometerPhotoField
              photo={odometerPhoto}
              ending
              disabled={saving}
              onError={setError}
              onChange={(value) => { setOdometerPhoto(value); setError(null); }}
            />
          </View>
        ) : null}

        <View>
          <View style={styles.sectionHeading}>
            <Text style={styles.label}>Received by</Text>
            <Text style={styles.optional}>Required</Text>
          </View>
          <TextInput
            value={receiver}
            onChangeText={setReceiver}
            maxLength={120}
            autoCapitalize="words"
            placeholder="Recipient’s full name"
            placeholderTextColor={Brand.inkMuted}
            accessibilityLabel="Name of the person who received the load"
            editable={!saving}
            style={styles.input}
          />
        </View>

        <View>
          {endingOdometer ? (
            <Pressable accessibilityRole="button" accessibilityState={{ expanded: loadPhotoExpanded }}
              disabled={saving || !!photo} onPress={() => setShowLoadPhoto((value) => !value)} style={styles.loadToggle}>
              <Icon name="camera" size={18} color={Brand.blue} />
              <View style={styles.loadCopy}>
                <Text style={styles.label}>{photo ? 'Load photo attached' : 'Load photo'}</Text>
                <Text style={styles.optional}>Optional</Text>
              </View>
              {photo ? null : <Icon name={loadPhotoExpanded ? 'close' : 'plus'} size={16} color={Brand.blue} />}
            </Pressable>
          ) : <Text style={styles.label}>{late ? 'Photo of the load' : 'Photo of the load (optional)'}</Text>}

          {loadPhotoExpanded && (photo ? (
            <View style={styles.preview}>
              <Image source={{ uri: photo.uri }} style={styles.previewImage} contentFit="cover" />
              <Pressable
                accessibilityRole="button"
                accessibilityLabel="Remove this photo"
                disabled={saving}
                onPress={() => setPhoto(null)}
                style={styles.previewRemove}>
                <Icon name="close" size={16} color={Brand.surface} />
              </Pressable>
            </View>
          ) : (
            <View style={styles.captureRow}>
              <Pressable
                accessibilityRole="button"
                accessibilityLabel="Take a photo of the delivered load"
                disabled={saving}
                onPress={shoot}
                style={({ pressed }) => [styles.capture, pressed && { backgroundColor: Brand.tint }]}>
                <Icon name="camera" size={20} color={Brand.blue} />
                <Text style={styles.captureText}>Take photo</Text>
              </Pressable>
              <Pressable
                accessibilityRole="button"
                accessibilityLabel="Choose a photo from the gallery"
                disabled={saving}
                onPress={pick}
                style={({ pressed }) => [styles.capture, pressed && { backgroundColor: Brand.tint }]}>
                <Icon name="clipboard" size={20} color={Brand.blue} />
                <Text style={styles.captureText}>From gallery</Text>
              </Pressable>
            </View>
          ))}
        </View>
      </ScrollView>
    </Sheet>
  );
}

const styles = StyleSheet.create({
  content: { gap: Spacing.three, paddingBottom: Spacing.one },
  ending: { gap: Spacing.two },
  sectionHeading: { flexDirection: 'row', alignItems: 'baseline', justifyContent: 'space-between', gap: Spacing.two },
  label: { fontSize: 14, fontWeight: '700', color: Brand.ink },
  optional: { fontSize: 12, color: Brand.inkMuted },
  startReading: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'space-between', gap: Spacing.one },
  reading: { fontSize: 13, color: Brand.blue, fontWeight: '700', fontVariant: ['tabular-nums'] },
  loadToggle: {
    minHeight: Hit.min, flexDirection: 'row', alignItems: 'center', gap: Spacing.two, padding: Spacing.two,
    borderWidth: 1, borderColor: Brand.line, borderRadius: Radius.card,
  },
  loadCopy: { flex: 1, gap: Spacing.half },
  input: {
    marginTop: 6,
    minHeight: 46,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: Brand.line,
    paddingHorizontal: Spacing.three,
    fontSize: 15,
    color: Brand.ink,
    backgroundColor: Brand.surface,
  },

  captureRow: { flexDirection: 'row', gap: Spacing.two, marginTop: 6 },
  capture: {
    flex: 1,
    minHeight: Hit.min + 12,
    alignItems: 'center',
    justifyContent: 'center',
    gap: 4,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderStyle: 'dashed',
    borderColor: Brand.blue,
  },
  captureText: { fontSize: 13, fontWeight: '600', color: Brand.blue },

  preview: {
    marginTop: 6,
    height: 160,
    borderRadius: Radius.control,
    overflow: 'hidden',
    backgroundColor: Brand.tint,
  },
  previewImage: { width: '100%', height: '100%' },
  previewRemove: {
    position: 'absolute',
    top: Spacing.two,
    right: Spacing.two,
    width: 32,
    height: 32,
    alignItems: 'center',
    justifyContent: 'center',
    borderRadius: Radius.full,
    backgroundColor: 'rgba(31,31,31,0.65)',
  },

  hintText: { fontSize: 13, color: Brand.inkMuted },

  save: {
    minHeight: Hit.min + Spacing.two,
    flexDirection: 'row',
    gap: Spacing.two,
    alignItems: 'center',
    justifyContent: 'center',
    borderRadius: Radius.card,
    backgroundColor: Brand.success,
  },
  saveText: { fontSize: 15, fontWeight: '700', color: Brand.surface },
  saveDisabled: { backgroundColor: Brand.line },
  saveDisabledText: { color: Brand.inkMuted },
  pressed: { opacity: 0.85 },
  error: { fontSize: 13, color: Brand.red, backgroundColor: Brand.redBg, padding: Spacing.two, borderRadius: Radius.control },
});
