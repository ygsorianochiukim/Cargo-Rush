import Constants, { ExecutionEnvironment } from 'expo-constants';
import { isDevice } from 'expo-device';
import type { NotificationResponse } from 'expo-notifications';
import { Platform } from 'react-native';

const projectId = Constants.easConfig?.projectId ?? Constants.expoConfig?.extra?.eas?.projectId;
const expoGo = Constants.executionEnvironment === ExecutionEnvironment.StoreClient;
const manilaDay = new Intl.DateTimeFormat('en-PH', { dateStyle: 'short', timeZone: 'Asia/Manila' });

export const pushUnavailable = expoGo || !projectId
  ? 'Phone reminders are available in a configured Cargo Rush Owners build.'
  : !isDevice ? 'Use Cargo Rush Owners on a phone to receive reminders.' : null;

export async function getPushToken(): Promise<string> {
  if (pushUnavailable) throw new Error(pushUnavailable);
  const Notifications = await import('expo-notifications');
  if (Platform.OS === 'android') {
    await Notifications.setNotificationChannelAsync('owner-trips', {
      name: 'Upcoming trips',
      importance: Notifications.AndroidImportance.DEFAULT,
    });
  }
  let permission = await Notifications.getPermissionsAsync();
  if (!permission.granted && permission.canAskAgain) permission = await Notifications.requestPermissionsAsync();
  if (!permission.granted) throw new Error('Allow notifications in your phone settings, then try again.');

  return (await Notifications.getExpoPushTokenAsync({ projectId })).data;
}

export function listenForTripReminders(openTrips: (view: 'today' | 'upcoming') => void): () => void {
  if (pushUnavailable) return () => undefined;

  let active = true;
  let subscription: { remove(): void } | undefined;
  void import('expo-notifications').then((Notifications) => {
    if (!active) return;
    Notifications.setNotificationHandler({
      handleNotification: async () => ({
        shouldShowBanner: true,
        shouldShowList: true,
        shouldPlaySound: true,
        shouldSetBadge: false,
      }),
    });

    function open(response: NotificationResponse | null) {
      const data = response?.notification.request.content.data;
      if (data?.screen !== 'trips') return;
      Notifications.clearLastNotificationResponse();
      const now = new Date();
      const departure = new Date(typeof data.scheduledAt === 'string' ? data.scheduledAt : '');
      const upcoming = departure.getTime() > now.getTime() && manilaDay.format(departure) !== manilaDay.format(now);
      openTrips(upcoming ? 'upcoming' : 'today');
    }

    subscription = Notifications.addNotificationResponseReceivedListener(open);
    open(Notifications.getLastNotificationResponse());
  }).catch((error: unknown) => console.warn('Could not initialize owner trip reminders.', error));

  return () => {
    active = false;
    subscription?.remove();
  };
}
