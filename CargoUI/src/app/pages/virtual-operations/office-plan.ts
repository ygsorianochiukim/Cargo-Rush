import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';
import { OfficeCapacity } from './office-capacity';
import { bed, chair, furnishing, table, workstation } from './office-furniture';
import {
  adminWorkstations,
  adminMeetingSeats,
  aiWorkstations,
  crewBeds,
  crewSofas,
  officeRightWall,
} from './office-furniture-layout';
import { box, groundTransform, Palette, polygon, project } from './office-projection';
import type { Zone } from './office-activity';
import { agentActivities } from './office-agent-activity';
import {
  garageBayLength,
  garageLeft,
  garageRight,
  officeRoomTransform,
  officeZones,
  projectRoom,
} from './office-layout';

const timber = ['#e4b47d', '#b37f50', '#9b6949'] as const;
const walnut = ['#c68857', '#9b6245', '#754d3c'] as const;
const oak = ['#ffe2b4', '#d4a471', '#b9875b'] as const;
const wall = ['#fff6df', '#e8d7ba', '#b5a79a'] as const;
const steel = ['#b6cfd5', '#708f9e', '#536c7a'] as const;
const night = ['#46687e', '#304959', '#253948'] as const;
const teal = ['#7bbcaf', '#50968b', '#42796f'] as const;
const cyan = ['#83d7dd', '#3b9ba8', '#327685'] as const;
const clay = ['#f4a981', '#bf7357', '#a15f4f'] as const;
const paper = ['#fff3d6', '#e3d5b6', '#c5ae8f'] as const;
const soil = ['#bd8767', '#a76a56', '#854b3d'] as const;
const slab = ['#aeb8bf', '#708899', '#5a7081'] as const;
const leaf = ['#80b989', '#5b956e', '#427763'] as const;

function sofa(x: number, y: number, cushions: Palette) {
  return furnishing(
    box(x, y, 114, 31, 9, walnut),
    ...[9, 42, 75].map((dx) => box(x + dx, y + 12, 30, 18, 13, cushions, 9)),
    box(x, y, 114, 7, 26, cushions, 9),
    box(x, y + 7, 8, 24, 20, cushions, 9),
    box(x + 106, y + 7, 8, 24, 20, cushions, 9),
    box(x + 12, y + 10, 10, 7, 18, clay, 13),
    box(x + 91, y + 10, 10, 7, 18, oak, 13),
  );
}

function planter(x: number, y: number) {
  return furnishing(
    box(x - 6, y - 6, 12, 12, 8, soil),
    box(x - 8, y - 7, 16, 14, 18, leaf, 8),
    box(x - 4, y - 5, 10, 9, 23, leaf, 17),
  );
}

function flowerPot(x: number, y: number, base = 0) {
  const pot = box(x - 7, y - 5, 14, 10, base + 8, clay, base);
  const bouquets = [
    { dx: -5, dy: 1, z: 20, color: '#ec7997' },
    { dx: 0, dy: -2, z: 25, color: '#ffc568' },
    { dx: 6, dy: 2, z: 20, color: '#ae8ae1' },
  ];
  const flowers = bouquets.flatMap(({ dx, dy, z, color }) => {
    const cx = x + dx;
    const cy = y + dy;
    const top = base + z;
    return [
      {
        points: polygon([
          [x - 1, y, base + 7],
          [x + 1, y, base + 7],
          [cx + 1, cy, top],
          [cx - 1, cy, top],
        ]),
        fill: '#4c855e',
      },
      {
        points: polygon([
          [cx - 6, cy, top],
          [cx - 3, cy - 3, top + 4],
          [cx + 2, cy - 3, top + 5],
          [cx + 6, cy, top],
          [cx + 3, cy + 2, top - 3],
          [cx - 3, cy + 2, top - 3],
        ]),
        fill: color,
      },
      {
        points: polygon([
          [cx - 2, cy, top + 2],
          [cx, cy - 1, top + 4],
          [cx + 2, cy, top + 2],
          [cx, cy + 1, top],
        ]),
        fill: '#fff2a5',
      },
    ];
  });
  return { ...furnishing(pot), faces: [...pot.faces, ...flowers] };
}

function coffee(x: number, y: number, width = 38) {
  return furnishing(
    box(x - width / 2, y - 10, width, 19, 14, walnut),
    box(x - width / 2 - 1, y - 11, width + 2, 21, 16, oak, 14),
    box(x - 9, y - 8, 17, 12, 27, night, 16),
    box(x + 10, y + 1, 5, 5, 22, paper, 16),
  );
}

function panel(x: number, y: number, width: number, bottom: number, top: number) {
  return {
    originX: x,
    face: polygon([
      [x, y, bottom],
      [x + width, y, bottom],
      [x + width, y, top],
      [x, y, top],
    ]),
  };
}

function roomAt(x: number): Zone {
  if (x >= 986) return 'admin';
  return x >= 516 ? 'garage' : 'crew';
}

@Component({
  selector: 'app-office-plan',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { 'aria-hidden': 'true', style: 'display:block;pointer-events:none' },
  templateUrl: './office-plan.html',
  styleUrl: './office-plan.css',
})
export class OfficePlan {
  readonly animate = input(true);
  readonly capacity = input.required<OfficeCapacity>();

  protected readonly width = computed(() => this.capacity().width);
  protected readonly height = computed(() => this.capacity().height);
  protected readonly ground = groundTransform;
  protected readonly bayLength = garageBayLength;
  protected readonly loungeFurniture = crewSofas;
  protected readonly floors = computed(() => [
    { x: 22, y: 150, w: 490, h: this.capacity().fronts.crew - 150, fill: 'url(#cr-oak)' },
    {
      x: garageLeft,
      y: 150,
      w: garageRight - garageLeft,
      h: this.capacity().fronts.garage - 150,
      fill: 'url(#cr-concrete)',
    },
    { x: 990, y: 31, w: officeRightWall - 990, h: 218, fill: 'url(#cr-agent-tile)' },
    {
      x: 990,
      y: 249,
      w: officeRightWall - 990,
      h: this.capacity().fronts.admin - 249,
      fill: 'url(#cr-oak)',
    },
  ]);
  protected readonly bases = computed(() => [
    box(18, 146, 498, this.capacity().fronts.crew - 142, 0, slab, -11),
    box(516, 150, garageRight - 512, this.capacity().fronts.garage - 146, 0, slab, -11),
    box(986, 27, officeRightWall - 982, this.capacity().fronts.admin - 23, 0, slab, -11),
  ]);
  protected readonly walls = computed(() => [
    box(22, 150, 490, 6, 31, wall),
    box(22, 156, 6, this.capacity().fronts.crew - 156, 23, wall),
    box(garageLeft, 150, 6, this.capacity().fronts.garage - 150, 19, steel),
    box(990, 31, officeRightWall - 990, 6, 32, wall),
    box(990, 37, 6, this.capacity().fronts.admin - 37, 22, wall),
    box(996, 246, 103, 5, 16, wall),
    box(1162, 246, officeRightWall - 1162, 5, 16, wall),
  ]);
  protected readonly edges = computed(() => {
    const { crew, garage, admin } = this.capacity().fronts;
    return [
      box(28, crew - 6, 441, 6, 8, wall),
      box(497, crew - 6, 15, 6, 8, wall),
      box(506, 156, 6, crew - 162, 9, wall),
      box(garageLeft + 6, garage - 6, garageRight - garageLeft - 6, 6, 8, steel),
      box(996, admin - 6, officeRightWall - 996, 6, 8, wall),
      box(officeRightWall - 6, 37, 6, admin - 43, 9, wall),
    ];
  });
  protected readonly panels = [
    ...[69, 162, 265, 388].map((x) => panel(x, 156.1, 56, 7, 23)),
    panel(1010, 37.1, 257, 8, 24),
  ];
  protected readonly foregroundDesks = computed(() =>
    [...adminWorkstations, ...this.capacity().desks]
      .map(({ x, y, angle }) => workstation(x, y, angle, cyan))
      .sort((a, b) => a.depth - b.depth),
  );
  protected readonly furnishings = computed(() => {
    const { beds, desks, garageExtension } = this.capacity();
    const [chat, breakRoom, flowers] = agentActivities;
    return [
      ...[...crewBeds, ...beds].map(({ x, y }, index) => bed(x, y, index % 2 === 0 ? teal : steel)),
      ...crewSofas.map(({ x, y }, index) => sofa(x, y, index < 3 ? teal : steel)),
      ...[85, 220, 354].map((x) =>
        furnishing(
          table(x + 29, 306, 58, 15, 11),
          box(x + 8, 302, 10, 7, 12, paper, 11),
          box(x + 34, 305, 7, 4, 14, clay, 11),
        ),
      ),
      ...aiWorkstations.flatMap(({ x, y, seat }) => [
        workstation(x, y, 0, cyan),
        chair(seat.x, seat.y, 0),
      ]),
      ...[...adminWorkstations, ...desks].map(({ angle, seat }) => chair(seat.x, seat.y, angle)),
      coffee(466, 226, 46),
      coffee(1237, 280, 38),
      coffee(breakRoom.spot.x + 19, breakRoom.spot.y - 6, 24),
      furnishing(
        chair(chat.spot.x - 13, chat.spot.y, 90, false),
        table(chat.spot.x, chat.spot.y - 3, 14, 18, 11),
        chair(chat.spot.x + 13, chat.spot.y, 90, false),
      ),
      flowerPot(flowers.spot.x - 20, flowers.spot.y - 5),
      flowerPot(1127, 317, 17),
      flowerPot(468, 320),
      flowerPot(1214, 225),
      furnishing(
        table(1122.5, 317.5, 129, 23, 17, 0, walnut),
        box(1090, 311, 24, 7, 19, paper, 17),
        box(1150, 314, 11, 7, 19, teal, 17),
      ),
      ...adminMeetingSeats.map(({ x, y }) => chair(x, y, y < 300 ? 180 : 0, false)),
      furnishing(box(1008, 299, 30, 7, 29, night), box(1013, 306, 19, 1, 24, cyan, 17)),
      furnishing(box(1238, 189, 18, 29, 27, night), box(1241, 218, 12, 1, 22, cyan, 19)),
      furnishing(box(1261, 189, 18, 29, 25, night), box(1264, 218, 12, 1, 20, cyan, 17)),
      furnishing(
        box(541, 410 + garageExtension, 28, 20, 12, timber),
        box(546, 414 + garageExtension, 17, 13, 21, oak, 12),
      ),
      furnishing(
        box(923, 414 + garageExtension, 26, 20, 12, timber),
        box(929, 418 + garageExtension, 17, 11, 23, walnut, 12),
      ),
      ...[49, 481].map((x) => planter(x, 202)),
      planter(45, 431),
      planter(490, 427),
      planter(1007, 435),
      planter(1009, 215),
      planter(1215, 389),
    ].sort((a, b) => a.depth - b.depth);
  });
  protected readonly rooms = computed(() =>
    officeZones.map((zone) => {
      const inRoom = ({ originX }: { originX: number }) => roomAt(originX) === zone;
      const furnishings = this.furnishings().filter(inRoom);
      const desks = this.foregroundDesks().filter(inRoom);
      return {
        zone,
        transform: officeRoomTransform(zone, this.capacity().fronts.crew),
        bases: this.bases().filter(inRoom),
        floors: this.floors().filter(({ x }) => roomAt(x) === zone),
        walls: this.walls().filter(inRoom),
        edges: this.edges().filter(inRoom),
        panels: this.panels.filter(inRoom),
        furnishings,
        desks,
        shadows: [...furnishings, ...desks].flatMap(({ shadow }) => (shadow ? [shadow] : [])),
      };
    }),
  );
  protected readonly bedRows = computed(() => this.capacity().beds.filter(({ x }) => x === 62));
  protected readonly deskRows = computed(() => this.capacity().desks.filter(({ x }) => x === 1044));
  protected readonly warehouseRows = computed(() =>
    this.capacity().warehouse.filter(({ x }) => x === 602),
  );
  protected readonly signs = computed(() => {
    const sign = (
      label: string,
      zone: Zone,
      x: number,
      y: number,
      color: string,
      width: number,
    ) => ({ label, ...projectRoom({ x, y }, zone, this.capacity().fronts.crew, 39), color, width });
    return [
      sign('DRIVERS & HELPERS QUARTERS', 'crew', 42, 150, '#435c58', 220),
      sign('TRUCK GARAGE', 'garage', 763, 215, '#455d73', 124),
      sign('AI AGENT OFFICE', 'admin', 1007, 79, '#365a72', 126),
      sign('ADMIN OFFICE', 'admin', 1007, 35, '#765540', 115),
    ];
  });
  protected readonly steam = computed(() => [
    project({ x: 469, y: 224 }, 27),
    projectRoom({ x: 1240, y: 278 }, 'admin', this.capacity().fronts.crew, 27),
  ]);
}
