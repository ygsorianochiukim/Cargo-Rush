import type { ComponentProps } from 'react';

import { PhotoField } from '@/components/photo-field';

type Props = Pick<ComponentProps<typeof PhotoField>, 'photo' | 'onChange' | 'onError' | 'disabled'> & {
  ending?: boolean;
};

export function OdometerPhotoField({ ending = false, ...props }: Props) {
  return (
    <PhotoField
      {...props}
      subject="odometer"
      icon="gauge"
      title={ending ? 'New odometer photo' : 'Frame the full reading'}
      hint="Keep every digit of the total kilometer reading in frame."
    />
  );
}
