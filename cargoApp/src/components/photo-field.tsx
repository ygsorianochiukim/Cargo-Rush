import { Image } from 'expo-image';
import * as ImagePicker from 'expo-image-picker';
import { Platform, Pressable, StyleSheet, Text, View } from 'react-native';

import { Icon, IconName } from '@/components/ui/icon';
import { Brand, Hit, Radius, Spacing } from '@/constants/theme';
import { ProofPhoto } from '@/models/delivery/delivery.model';

export function PhotoField({ photo, onChange, onError, disabled = false, subject, title, hint, icon, previewHeight = 92, cameraOnly = false }: {
  photo: ProofPhoto | null;
  onChange: (photo: ProofPhoto | null) => void;
  onError: (message: string) => void;
  disabled?: boolean;
  subject: string;
  title: string;
  hint: string;
  icon: IconName;
  previewHeight?: number;
  cameraOnly?: boolean;
}) {
  async function pick(camera: boolean) {
    try {
      if (camera && Platform.OS !== 'web' && !(await ImagePicker.requestCameraPermissionsAsync()).granted) {
        onError(cameraOnly ? 'Allow camera access to take a branch photo.' : 'Allow camera access or choose a photo from your gallery.');
        return;
      }

      const options: ImagePicker.ImagePickerOptions = {
        mediaTypes: 'images',
        quality: 0.8,
        preferredAssetRepresentationMode: ImagePicker.UIImagePickerPreferredAssetRepresentationMode.Compatible,
      };
      const result = camera
        ? await ImagePicker.launchCameraAsync(options)
        : await ImagePicker.launchImageLibraryAsync(options);
      const asset = result.canceled ? null : result.assets[0];
      if (asset) {
        onChange({
          uri: asset.uri,
          name: asset.fileName ?? `${subject}.jpg`,
          type: asset.mimeType ?? 'image/jpeg',
        });
      }
    } catch {
      onError('Could not open the image picker. Try again.');
    }
  }

  return (
    <View style={styles.field}>
      {photo ? (
        <>
          <Image source={{ uri: photo.uri }} style={[styles.preview, { height: previewHeight }]} contentFit="contain" accessibilityLabel={`${subject} photo preview`} />
          <View style={styles.attached}>
            <View style={styles.photoLabel}>
              <Icon name="camera" size={16} color={Brand.blue} />
              <Text style={styles.title}>Photo attached</Text>
            </View>
            <Pressable
              accessibilityRole="button"
              accessibilityLabel={`Replace ${subject} photo`}
              disabled={disabled}
              onPress={() => onChange(null)}
              style={({ pressed }) => [styles.replace, pressed && styles.pressed]}>
              <Text style={styles.linkText}>Replace</Text>
            </Pressable>
          </View>
        </>
      ) : (
        <>
          <View style={styles.instructions}>
            <View style={styles.icon}><Icon name={icon} size={23} color={Brand.blue} /></View>
            <View style={styles.copy}>
              <Text style={styles.title}>{title}</Text>
              <Text style={styles.hint}>{hint}</Text>
            </View>
          </View>
          <View style={styles.actions}>
            <Pressable accessibilityRole="button" accessibilityLabel={`Take ${subject} photo`} disabled={disabled}
              onPress={() => pick(true)} style={({ pressed }) => [styles.action, styles.camera, pressed && styles.pressed]}>
              <Icon name="camera" size={17} color={Brand.surface} />
              <Text style={styles.cameraText}>Take photo</Text>
            </Pressable>
            {!cameraOnly ? (
              <Pressable accessibilityRole="button" accessibilityLabel={`Choose ${subject} photo`} disabled={disabled}
                onPress={() => pick(false)} style={({ pressed }) => [styles.action, styles.gallery, pressed && styles.pressed]}>
                <Text style={styles.linkText}>Choose photo</Text>
              </Pressable>
            ) : null}
          </View>
        </>
      )}
    </View>
  );
}

const styles = StyleSheet.create({
  field: { gap: Spacing.two, padding: Spacing.two + Spacing.one, borderRadius: Radius.panel, backgroundColor: Brand.tint },
  instructions: { flexDirection: 'row', alignItems: 'center', gap: Spacing.two + Spacing.one },
  icon: { width: Hit.min, height: Hit.min, borderRadius: Radius.card, backgroundColor: Brand.surface, alignItems: 'center', justifyContent: 'center' },
  copy: { flex: 1, gap: Spacing.one },
  title: { color: Brand.ink, fontSize: 14, fontWeight: '700' },
  hint: { color: Brand.inkMuted, fontSize: 13, lineHeight: 18 },
  actions: { flexDirection: 'row', gap: Spacing.two },
  action: {
    flex: 1, minHeight: Hit.min, padding: Spacing.two, gap: Spacing.one,
    flexDirection: 'row', alignItems: 'center', justifyContent: 'center', borderRadius: Radius.control,
  },
  camera: { backgroundColor: Brand.blue },
  gallery: { backgroundColor: Brand.surface },
  pressed: { opacity: 0.8 },
  cameraText: { color: Brand.surface, fontWeight: '700', fontSize: 13, textAlign: 'center' },
  linkText: { color: Brand.blue, fontWeight: '700', fontSize: 13, textAlign: 'center' },
  attached: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap' },
  photoLabel: { flexDirection: 'row', alignItems: 'center', gap: Spacing.two },
  replace: { minHeight: Hit.min, paddingHorizontal: Spacing.two, justifyContent: 'center' },
  preview: { width: '100%', borderRadius: Radius.control, backgroundColor: Brand.shell },
});
