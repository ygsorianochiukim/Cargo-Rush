import { describe, expect, it } from 'vitest';
import { officePose, Zone } from './office-activity';
import { officeCapacity } from './office-capacity';
import { project, camera } from './office-projection';
import { garageLeft, garageTop, projectRoom } from './office-layout';
import { officeRightWall } from './office-furniture-layout';

describe('live office capacity', () => {
  it('gives a large roster distinct places inside the expanded scene', () => {
    const roster = { crew: 33, garage: 19, admin: 17 };
    const capacity = officeCapacity(roster, 14);
    const points = (Object.keys(roster) as Zone[]).flatMap((zone) =>
      capacity.homes[zone]
        .slice(0, roster[zone])
        .map((point) => projectRoom(point, zone, capacity.fronts.crew)),
    );
    expect(points).toHaveLength(69);
    expect(new Set(points.map(({ x, y }) => `${x}:${y}`)).size).toBe(69);
    for (const point of points) {
      const { x, y } = point;
      expect(x).toBeGreaterThan(0);
      expect(y).toBeGreaterThan(0);
      expect(x).toBeLessThan(capacity.width);
      expect(y).toBeLessThan(capacity.height);
    }
  });

  it('adds numbered rows without shifting existing bays and places warehouse staff past the last row', () => {
    const people = { crew: 1, garage: 20, admin: 1 };
    const small = officeCapacity(people, 6);
    const expanded = officeCapacity(people, 14);
    const bays = expanded.garage.flatMap(({ bays }) => bays);
    expect(expanded.garage[0]).toEqual(small.garage[0]);
    expect(bays[13].number).toBe(14);
    expect(bays[13].y).toBeGreaterThan(bays[7].y);
    expect(Math.min(...expanded.homes.garage.map(({ y }) => y))).toBeGreaterThan(bays[13].divider);

    const home = expanded.homes.garage[0];
    for (let time = 0; time < 70_000; time += 200) {
      expect(
        officePose(home, 'garage', 0, time, undefined, undefined, expanded.garageExtension).y,
      ).toBeGreaterThan(bays[13].divider);
    }
  });

  it('aligns the two offices across the top and docks the six garage bays below the quarters', () => {
    const plan = officeCapacity({ crew: 40, admin: 28, garage: 0 }, 6);
    const front = plan.fronts.crew;
    const crew = project({ x: 512, y: front });
    const admin = projectRoom({ x: 990, y: plan.fronts.admin }, 'admin', front);
    expect(admin.x - crew.x).toBeCloseTo(5 * camera.a);
    expect(admin.y - crew.y).toBeCloseTo(5 * camera.b);
    expect(projectRoom({ x: officeRightWall, y: 31 }, 'admin', front).x).toBeGreaterThan(admin.x);

    const garage = projectRoom({ x: garageLeft, y: garageTop }, 'garage', front);
    const crewCorner = project({ x: 22, y: front });
    expect(garage.x).toBeCloseTo(crewCorner.x);
    expect(garage.y).toBeCloseTo(crewCorner.y);
    expect(plan.garage[0].bays).toHaveLength(6);
    expect(new Set(plan.garage[0].bays.map(({ x }) => x)).size).toBe(1);
    expect(new Set(plan.garage[0].bays.map(({ divider }) => divider)).size).toBe(6);
  });
});
