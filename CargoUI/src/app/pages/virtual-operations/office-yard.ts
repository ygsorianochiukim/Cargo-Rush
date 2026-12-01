import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  computed,
  effect,
  input,
  output,
  signal,
  viewChild,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { interval } from 'rxjs';

import { FleetMonitor, fleetLabels, YardSnapshot } from './fleet-monitor';
import { GarageTruck, parkedTruckBounds } from './garage-truck';
import {
  FloorPoint,
  ConversationPair,
  OfficePose,
  OfficeStation,
  StationVisit,
  employeeZone,
  homePositions,
  Zone,
  officePose,
  stationForEmployee,
  stations,
} from './office-activity';
import { OfficeDesk, agentsPerPage, officeAgentPage } from './office-agents';
import {
  AgentActivity,
  AgentVisit,
  agentActivities,
  agentPose,
  agentVisitTime,
  agentWalkTime,
  automaticAgentVisit,
  startAgentVisit,
} from './office-agent-activity';
import { OfficeCamera } from './office-camera';
import { officeCapacity } from './office-capacity';
import { bedCoverHeight, chairSeatHeight } from './office-furniture';
import { adminWorkstations } from './office-furniture-layout';
import { OfficePlan } from './office-plan';
import { garageLeft, garageRight, garageTop, projectRoom } from './office-layout';
import { project } from './office-projection';
import { Appearance, OperationsAvatar } from './operations-avatar';

export interface OfficePerson {
  id: string;
  name: string;
  room: string;
  position: string;
  appearance: Appearance;
  work_status: 'available' | 'assigned' | 'on_delivery' | 'unknown';
  activity: {
    page: string;
    task: 'Adding a trip' | 'Editing a trip' | null;
    tab_status: 'active' | 'background';
  } | null;
}

@Component({
  selector: 'app-office-yard',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FleetMonitor, GarageTruck, OfficeCamera, OfficePlan, OperationsAvatar],
  styleUrls: ['./office-yard.css', './office-motion.css'],
  templateUrl: './office-yard.html',
})
export class OfficeYard {
  readonly yard = input.required<YardSnapshot>();
  readonly people = input.required<OfficePerson[]>();
  readonly agentDesks = input.required<OfficeDesk[]>();
  readonly focusedAgentId = input<string | null>(null);
  readonly agentsReady = input.required<boolean>();
  readonly discordOnline = input.required<boolean>();
  readonly followedId = input<string | null>(null);
  readonly personSelected = output<string>();
  readonly truckSelected = output<string>();
  readonly deskSelected = output<OfficeDesk>();
  readonly stopFollowing = output<void>();

  private readonly time = signal(0);
  private readonly selectedAgentPage = signal(0);
  private readonly viewport = viewChild<ElementRef<HTMLDivElement>>('viewport');
  protected readonly camera = viewChild(OfficeCamera);
  private readonly visits = signal<Record<string, StationVisit>>({});
  private readonly agentVisit = signal<(AgentVisit & { page: number }) | null>(null);
  private nextAgent = 0;
  protected readonly motion = signal(
    typeof matchMedia === 'undefined' || !matchMedia('(prefers-reduced-motion: reduce)').matches,
  );
  protected readonly notice = signal('');
  protected readonly zoomPercent = computed(() => Math.round((this.camera()?.zoom() ?? 1) * 100));
  private readonly counts = computed(
    () => {
      const counts: Record<Zone, number> = { crew: 0, garage: 0, admin: 0 };
      for (const person of this.people()) counts[employeeZone(person.room)]++;
      return counts;
    },
    { equal: (a, b) => a.crew === b.crew && a.garage === b.garage && a.admin === b.admin },
  );
  private readonly fleetSize = computed(() => this.yard().fleet.length);
  protected readonly capacity = computed(() => officeCapacity(this.counts(), this.fleetSize()));
  protected readonly width = computed(() => this.capacity().width);
  protected readonly height = computed(() => this.capacity().height);
  protected readonly stations = computed(() =>
    stations.map((station) => {
      const y = station.y + (station.zone === 'garage' ? this.capacity().garageExtension : 0);
      return { ...station, y, screen: this.projectInRoom({ x: station.x, y }, station.zone) };
    }),
  );
  protected readonly fleetLabels = fleetLabels;
  protected readonly truckWidth = computed(() => (parkedTruckBounds.width / this.width()) * 100);
  protected readonly truckAnchor = `translate(${(-parkedTruckBounds.left / parkedTruckBounds.width) * 100}%, ${(-parkedTruckBounds.top / parkedTruckBounds.height) * 100}%)`;
  protected readonly agentPageCount = computed(() =>
    Math.max(1, Math.ceil(this.agentDesks().length / agentsPerPage)),
  );
  protected readonly agentPage = computed(() =>
    Math.min(this.selectedAgentPage(), this.agentPageCount() - 1),
  );
  protected readonly agentActivities = agentActivities;
  protected readonly agentHomes = computed(() =>
    officeAgentPage(this.agentDesks(), this.agentPage()),
  );
  protected readonly desks = computed(() => {
    const homes = this.agentHomes();
    const time = this.time();
    const commanded = this.agentVisit();
    const endOfCommand = commanded?.page === this.agentPage() ? commanded.started + agentVisitTime : 0;
    const visit =
      commanded && time < endOfCommand &&
      commanded.participants.every(({ id }) => homes.some(({ desk }) => desk.id === id))
        ? commanded
        : automaticAgentVisit(homes, time, endOfCommand);
    return homes.map((actor) => {
      const pose = agentPose(actor, homes, visit, time);
      const seated = pose.posture === 'working' || pose.posture === 'talking';
      const screen = this.projectInRoom(pose, 'admin', seated ? chairSeatHeight : 0);
      const facing =
        pose.facing ?? (pose.heading && (pose.heading.x || pose.heading.y) < 0 ? 'left' : 'right');
      return {
        ...actor,
        pose,
        facing,
        screen,
        depth: 200 + Math.round((screen.y / this.height()) * 1000),
      };
    });
  });
  protected readonly agentActivitySummary = computed(() =>
    this.desks()
      .filter(({ pose }) => (pose.icon || pose.walking) && !(pose.posture === 'talking' && pose.facing === 'left'))
      .map(({ desk, pose }) => `${desk.name} · ${pose.label}`)
      .join('  |  '),
  );

  protected readonly parking = computed(() => {
    const { fleet } = this.yard();
    return this.capacity().garage.flatMap(({ bays }) =>
      bays.flatMap((bay) => {
        const truck = fleet[bay.number - 1];
        if (!truck || truck.fleet_status === 'traveling') return [];
        return [{ truck, screen: this.projectInRoom(bay, 'garage') }];
      }),
    );
  });

  protected readonly placement = computed(() => {
    const { homes } = this.capacity();
    const nextSlot = { crew: 0, garage: 0, admin: 0 };
    const anchors = this.people().map((person) => {
      const zone = employeeZone(person.room);
      const slot = nextSlot[zone]++;
      return { person, zone, slot, home: homes[zone][slot] };
    });
    const partners = new Map<string, ConversationPair>();
    for (const zone of ['crew', 'admin'] as const) {
      const present = anchors.filter(
        (anchor) => anchor.zone === zone && anchor.person.work_status !== 'on_delivery',
      );
      for (let index = 0; index + 1 < present.length; index += 2) {
        partners.set(present[index].person.id, { key: index / 2, side: 0 });
        partners.set(present[index + 1].person.id, { key: index / 2, side: 1 });
      }
    }
    return { anchors, partners };
  });

  protected readonly actors = computed(() => {
    const time = this.time();
    const visits = this.visits();
    const { anchors, partners } = this.placement();
    const { garageExtension, height } = this.capacity();
    return anchors.map((anchor) => {
      const { home, person, zone, slot } = anchor;
      const visit = visits[person.id];
      const pose: OfficePose =
        person.work_status === 'on_delivery'
          ? { ...home, posture: 'standing', label: 'On delivery', icon: '↗', walking: false }
          : officePose(
              home,
              zone,
              slot,
              time,
              visit?.station.zone === zone &&
                (zone !== 'garage' || visit.garageOffset === garageExtension)
                ? visit
                : undefined,
              partners.get(person.id),
              garageExtension,
            );
      const screen = this.projectInRoom(
        pose,
        zone,
        pose.posture === 'sleeping' ? bedCoverHeight : 0,
      );
      const facing =
        pose.facing ??
        (pose.heading && project(pose.heading).x < project({ x: 0, y: 0 }).x
          ? ('left' as const)
          : ('right' as const));
      const atDesk =
        zone === 'admin' &&
        pose.posture === 'working' &&
        (slot < adminWorkstations.length || slot >= homePositions.admin.length);
      return {
        ...anchor,
        pose,
        screen,
        facing,
        atDesk,
        depth: 200 + Math.round((screen.y / height) * 1000),
      };
    });
  });

  protected readonly followed = computed(() =>
    this.actors().find((actor) => actor.person.id === this.followedId()),
  );

  constructor() {
    effect(() => {
      const id = this.focusedAgentId();
      if (!id) return;
      const index = this.agentDesks().findIndex((desk) => desk.id === id);
      if (index >= 0) this.selectedAgentPage.set(Math.floor(index / agentsPerPage));
    });

    interval(140)
      .pipe(takeUntilDestroyed())
      .subscribe(() => {
        if (this.motion()) this.time.update((time) => time + 140);
      });

    effect(() => {
      this.capacity();
      const camera = this.camera();
      if (camera?.fitted())
        queueMicrotask(() => {
          if (camera.fitted()) camera.fit();
        });
    });

    effect(() => {
      const id = this.followedId();
      const viewport = this.viewport()?.nativeElement;
      if (!id || !viewport) return;

      queueMicrotask(() => {
        if (this.followedId() !== id || !viewport.isConnected) return;
        viewport.scrollIntoView({ block: 'nearest' });
        const actor = this.followed();
        if (actor) this.panTo(actor.screen, 'auto');
        viewport.focus({ preventScroll: true });
      });
    });

    effect(() => {
      const actor = this.followed();
      if (actor)
        this.camera()?.keepVisible(actor.screen.x / this.width(), actor.screen.y / this.height());
    });
  }

  protected changeAgentPage(step: number): void {
    this.selectedAgentPage.set(
      Math.max(0, Math.min(this.agentPage() + step, this.agentPageCount() - 1)),
    );
  }

  protected doAgentActivity(activity: AgentActivity): void {
    const actors = this.desks();
    const focused = actors.findIndex(({ desk }) => desk.id === this.focusedAgentId());
    const visit = startAgentVisit(
      activity,
      actors.map(({ desk, pose }) => ({ desk, ...pose })),
      this.time() - (this.motion() ? 0 : agentWalkTime),
      focused >= 0 ? focused : this.nextAgent,
    );
    if (!visit) return;
    this.nextAgent++;
    this.agentVisit.set({ ...visit, page: this.agentPage() });
    this.stopFollowing.emit();
    this.camera()?.inspect();
    this.panTo(this.projectInRoom(activity.spot, 'admin'));
  }

  protected toggleMotion(): void {
    this.motion.update((running) => !running);
    if (this.motion()) this.notice.set('');
  }

  protected visit(station: OfficeStation): void {
    const followed = this.followed();
    if (
      this.followedId() &&
      (!followed || followed.zone !== station.zone || followed.person.work_status === 'on_delivery')
    ) {
      this.notice.set(
        'Choose a station in the followed employee’s room while their avatar is in the office.',
      );
      return;
    }

    if (!followed) this.panTo(this.projectInRoom(station, station.zone));
    const eligible = this.actors().filter(
      (actor) => actor.zone === station.zone && actor.person.work_status !== 'on_delivery',
    );
    const idle = eligible.filter((actor) => !actor.pose.walking && !actor.pose.icon);
    const candidates = idle.length ? idle : eligible;
    const nearest =
      followed ??
      candidates.sort(
        (a, b) =>
          Math.hypot(a.pose.x - station.x, a.pose.y - station.y) -
          Math.hypot(b.pose.x - station.x, b.pose.y - station.y),
      )[0];

    if (!nearest) {
      this.notice.set('No employee avatars are available in this room.');
      return;
    }

    const partner =
      station.posture === 'talking'
        ? [...idle, ...eligible].find((actor) => actor.person.id !== nearest.person.id)
        : undefined;
    if (station.posture === 'talking' && !partner) {
      this.notice.set('A conversation needs two avatars in the room.');
      return;
    }

    const started = this.time();
    this.visits.update((visits) => {
      const next = {
        ...visits,
        [nearest.person.id]: {
          started,
          from: nearest.pose,
          station: stationForEmployee(station, nearest.slot, 0, nearest.home),
          garageOffset: this.capacity().garageExtension,
        },
      };
      if (partner)
        next[partner.person.id] = {
          started,
          from: partner.pose,
          station: stationForEmployee(station, partner.slot, 1, partner.home),
        };
      return next;
    });
    const names = partner
      ? nearest.person.name + ' and ' + partner.person.name
      : nearest.person.name;
    this.notice.set(
      this.motion()
        ? names + ' → ' + station.label
        : 'Resume movement to send ' + names + ' to ' + station.label + '.',
    );
  }

  protected panTo(
    screen: FloorPoint,
    behavior: ScrollBehavior = this.motion() ? 'smooth' : 'auto',
  ): void {
    this.camera()?.center(screen.x / this.width(), screen.y / this.height(), behavior);
  }

  protected jumpTo(zone: Zone): void {
    const { crew, garage, admin } = this.capacity().fronts;
    const centers: Record<Zone, FloorPoint> = {
      crew: { x: 265, y: (150 + crew) / 2 },
      garage: { x: (garageLeft + garageRight) / 2, y: (garageTop + garage) / 2 },
      admin: { x: 1140, y: (31 + admin) / 2 },
    };
    this.stopFollowing.emit();
    this.camera()?.inspect();
    this.panTo(this.projectInRoom(centers[zone], zone));
  }

  private projectInRoom(point: FloorPoint, zone: Zone, elevation = 0): FloorPoint {
    return projectRoom(point, zone, this.capacity().fronts.crew, elevation);
  }
}
