import Constants from 'expo-constants';
import { expo } from '../../app.json';

export const APP_VERSION = Constants.expoConfig?.version ?? expo.version;
