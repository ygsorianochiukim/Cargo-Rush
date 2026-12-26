import { useState } from 'react';
import { StyleSheet, type StyleProp, type ViewStyle } from 'react-native';
import { TabTrigger, type TabTriggerProps } from 'expo-router/ui';

import { Brand } from '@/constants/theme';

type Props = Omit<TabTriggerProps, 'style'> & { style?: StyleProp<ViewStyle> };

export function NavigationLink({ style, ...props }: Props) {
  const [hovered, setHovered] = useState(false);
  const [focused, setFocused] = useState(false);
  return (
    <TabTrigger {...props}
      onHoverIn={() => setHovered(true)} onHoverOut={() => setHovered(false)}
      onFocus={() => setFocused(true)} onBlur={() => setFocused(false)}
      style={({ pressed }) => [style, hovered && styles.hover, focused && styles.focus, pressed && styles.press]}
    />
  );
}

const styles = StyleSheet.create({
  hover: { outlineWidth: 1, outlineColor: Brand.blue, outlineStyle: 'solid', outlineOffset: -1 },
  focus: { outlineWidth: 2, outlineColor: Brand.blue, outlineStyle: 'solid', outlineOffset: -2 },
  press: { opacity: 0.72 },
});
