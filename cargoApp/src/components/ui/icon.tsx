import { Image } from 'expo-image';
import { StyleProp, ImageStyle } from 'react-native';
import Svg, { Path } from 'react-native-svg';

import { Brand } from '@/constants/theme';

/**
 * The one `icon name -> asset` map for mobile (DESIGN.md section 7.3).
 * These are template PNGs in assets/images/icons, recoloured with `tintColor`.
 * They are generated from the same path data as the web SVG set, so both
 * clients draw identical shapes.
 */
const ICONS = {
  dashboard: require('@/assets/images/icons/dashboard.png'),
  shipments: require('@/assets/images/icons/shipments.png'),
  fleet: require('@/assets/images/icons/fleet.png'),
  profile: require('@/assets/images/icons/profile.png'),
  'chevron-right': require('@/assets/images/icons/chevron-right.png'),
  bell: require('@/assets/images/icons/bell.png'),
  search: require('@/assets/images/icons/search.png'),
  plus: require('@/assets/images/icons/plus.png'),
  'map-pin': require('@/assets/images/icons/map-pin.png'),
  clock: require('@/assets/images/icons/clock.png'),
  'chevron-left': require('@/assets/images/icons/chevron-left.png'),
  check: require('@/assets/images/icons/check.png'),
  close: require('@/assets/images/icons/close.png'),
  fuel: require('@/assets/images/icons/fuel.png'),
  billing: require('@/assets/images/icons/billing.png'),
  customers: require('@/assets/images/icons/customers.png'),
  incident: require('@/assets/images/icons/incident.png'),
  dispatch: require('@/assets/images/icons/dispatch.png'),
  route: require('@/assets/images/icons/route.png'),
  clipboard: require('@/assets/images/icons/clipboard.png'),
  camera: require('@/assets/images/icons/camera.png'),
  calendar: require('@/assets/images/icons/calendar.png'),
  gauge: require('@/assets/images/icons/gauge.png'),
} as const;

const OUTLINES = {
  trip: 'M8 18a3 3 0 1 1-6 0 3 3 0 1 1 6 0ZM22 6a3 3 0 1 1-6 0 3 3 0 1 1 6 0ZM7.2 15.8l1.4-1.4 2.1 2.1a2.8 2.8 0 0 0 4-4l-5.4-5.4a2.8 2.8 0 0 1 4-4l3.2 3.2',
  home: 'M3 10 12 3l9 7v9a2 2 0 0 1-2 2h-4v-7H9v7H5a2 2 0 0 1-2-2Z',
  wallet: 'M4 7V6a2 2 0 0 1 2-2h12v3M5 7h14a1 1 0 0 1 1 1v11a1 1 0 0 1-1 1H6a3 3 0 0 1-3-3V9a2 2 0 0 1 2-2Zm15 4h-4a2 2 0 0 0 0 4h4',
  bank: 'M2 9l10-6 10 6H2Zm3 3v6m4.5-6v6m5-6v6m4.5-6v6M2 21h20',
  storefront: 'M3 9l2-6h14l2 6M3 9h18a3 3 0 0 1-6 0 3 3 0 0 1-6 0 3 3 0 0 1-6 0Zm2 3v9h14v-9M10 21v-6h4v6',
  settings: 'M10 2h4l.7 2.6 2 .9 2.5-.9 2 3.5-1.9 1.8v4.2l1.9 1.8-2 3.5-2.5-.9-2 .9L14 22h-4l-.7-2.6-2-.9-2.5.9-2-3.5 1.9-1.8V9.9L2.8 8.1l2-3.5 2.5.9 2-.9ZM15.5 12a3.5 3.5 0 1 1-7 0 3.5 3.5 0 1 1 7 0Z',
} as const;

export type IconName = keyof typeof ICONS | keyof typeof OUTLINES;

export function isIconName(name: string): name is IconName {
  return name in OUTLINES || name in ICONS;
}

export type IconProps = {
  name: string;
  size?: number;
  color?: string;
  style?: StyleProp<ImageStyle>;
};

export function Icon({ name, size = 20, color = Brand.ink, style }: IconProps) {
  if (name in OUTLINES) {
    return <Svg width={size} height={size} viewBox="0 0 24 24" accessible={false}>
      <Path d={OUTLINES[name as keyof typeof OUTLINES]}
        fill="none" stroke={color} strokeWidth={1.8} strokeLinecap="round" strokeLinejoin="round" />
    </Svg>;
  }
  const source = ICONS[name as keyof typeof ICONS] ?? ICONS.dashboard;

  return (
    <Image
      source={source}
      tintColor={color}
      style={[{ width: size, height: size }, style]}
      contentFit="contain"
      accessible={false}
    />
  );
}
