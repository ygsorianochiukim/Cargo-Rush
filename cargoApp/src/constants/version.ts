import { isRunningInExpoGo } from 'expo';
import { nativeApplicationVersion, nativeBuildVersion } from 'expo-application';
import Constants from 'expo-constants';
import { expo } from '../../app.json';

// Expo Go's native build number belongs to the host, not Cargo Rush.
export const APP_VERSION = !isRunningInExpoGo() && nativeApplicationVersion && nativeBuildVersion
  ? `${nativeApplicationVersion} (${nativeBuildVersion})`
  : Constants.expoConfig?.version ?? expo.version;
