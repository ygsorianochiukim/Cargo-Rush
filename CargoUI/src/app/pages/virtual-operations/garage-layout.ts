import { garageTop } from './office-layout';

const bayCount = 6;
const bayPitch = 111;
export const garageRowDepth = bayCount * bayPitch;

export function garageRows(fleetSize: number) {
  return Array.from({ length: Math.max(1, Math.ceil(fleetSize / bayCount)) }, (_, row) => {
    const offset = row * garageRowDepth;
    return {
      offset,
      bays: Array.from({ length: bayCount }, (_, index) => {
        const divider = garageTop + (index + 1) * bayPitch + offset;
        return { number: row * bayCount + index + 1, divider, x: 722, y: divider - 38 };
      }),
    };
  });
}
