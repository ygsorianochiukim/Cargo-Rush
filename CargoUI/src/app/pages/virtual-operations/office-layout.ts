import type { FloorPoint, Zone } from './office-activity';
import { officeRightWall } from './office-furniture-layout';
import { camera, project } from './office-projection';

const crewLeft = 22;
const crewTop = 150;
const crewWidth = 490;
const officeDepth = crewWidth * (258 / 364);
const adminLeft = 990;
const adminTop = 31;
const adminWidth = crewWidth * (497 / 364);
const adminScaleX = adminWidth / (officeRightWall - adminLeft);
const adminScaleY = officeDepth / (454 - adminTop);

export const officeZones: readonly Zone[] = ['crew', 'admin', 'garage'];
export const garageLeft = 520;
export const garageRight = garageLeft + crewWidth * (369 / 364);
export const garageTop = 150;
export const garageDepth = crewWidth * (568 / 364);
export const garageBayLength = crewWidth * (146 / 364);

export function alignedOfficeFronts(crewExtra: number, adminExtra: number) {
  const extension = Math.max(crewExtra, adminExtra * adminScaleY);
  return {
    crew: crewTop + officeDepth + extension,
    admin: adminTop + (officeDepth + extension) / adminScaleY,
  };
}

function roomPlacement(zone: Zone, crewFront: number) {
  switch (zone) {
    case 'crew':
      return { x: 0, y: 0, sx: 1, sy: 1 };
    case 'admin':
      return {
        x: crewLeft + crewWidth + 5 - adminLeft * adminScaleX,
        y: crewTop - adminTop * adminScaleY,
        sx: adminScaleX,
        sy: adminScaleY,
      };
    case 'garage':
      return { x: crewLeft - garageLeft, y: crewFront - garageTop, sx: 1, sy: 1 };
  }
}

export function officeRoomMatrix(zone: Zone, crewFront: number) {
  const placement = roomPlacement(zone, crewFront);
  const { a, b, c, d, x, y } = camera;
  const { sx, sy } = placement;
  // Apply the room's floor scaling to SVG geometry already projected by the camera.
  const determinant = a * d - b * c;
  const xx = (a * d * sx - b * c * sy) / determinant;
  const xy = (a * c * (sy - sx)) / determinant;
  const yx = (b * d * (sx - sy)) / determinant;
  const yy = (a * d * sy - b * c * sx) / determinant;
  const origin = project(placement);
  return {
    a: xx,
    b: yx,
    c: xy,
    d: yy,
    x: origin.x - xx * x - xy * y,
    y: origin.y - yx * x - yy * y,
  };
}

export function officeRoomTransform(zone: Zone, crewFront: number): string {
  const { a, b, c, d, x, y } = officeRoomMatrix(zone, crewFront);
  return `matrix(${a} ${b} ${c} ${d} ${x} ${y})`;
}

export function projectRoom(
  point: FloorPoint,
  zone: Zone,
  crewFront: number,
  elevation = 0,
): FloorPoint {
  const screen = project(point, elevation);
  const { a, b, c, d, x, y } = officeRoomMatrix(zone, crewFront);
  return { x: a * screen.x + c * screen.y + x, y: b * screen.x + d * screen.y + y };
}
