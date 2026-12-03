import * as ImagePicker from 'expo-image-picker';
import { Platform } from 'react-native';

import { ProofPhoto } from '@/models/delivery/delivery.model';

export async function captureOdometerPhoto(): Promise<ProofPhoto | null> {
  if (Platform.OS === 'web') {
    throw new Error('Open Cargo Rush on your phone to photograph the odometer and start the trip.');
  }

  const permission = await ImagePicker.requestCameraPermissionsAsync();
  if (!permission.granted) {
    throw new Error('Allow camera access to photograph the odometer before starting the trip.');
  }

  const result = await ImagePicker.launchCameraAsync({ mediaTypes: 'images', quality: 0.75 });
  const asset = result.canceled ? null : result.assets[0];

  return asset ? {
    uri: asset.uri,
    name: asset.fileName ?? 'odometer.jpg',
    type: asset.mimeType ?? 'image/jpeg',
  } : null;
}
