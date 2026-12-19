export interface RoutePoint {
  lat: number;
  lng: number;
}

export interface MeasuredRoadRoute {
  metres: number;
  legs?: number[];
  path: RoutePoint[];
  source: 'truck' | 'driving';
}

export function routeFareCents(metres: number, centsPerKilometre: number): number {
  return Math.round(metres * centsPerKilometre / 1000);
}

export async function drivingRoadRoute(
  Route: Pick<typeof google.maps.routes.Route, 'computeRoutes'>, stops: RoutePoint[],
): Promise<MeasuredRoadRoute> {
  const { routes } = await Route.computeRoutes({
    origin: stops[0],
    intermediates: stops.slice(1, -1).map((location) => ({ location, vehicleStopover: true })),
    destination: stops[stops.length - 1],
    travelMode: 'DRIVING',
    routingPreference: 'TRAFFIC_UNAWARE',
    fields: ['distanceMeters', 'path', 'legs'],
  });
  const route = routes?.[0];
  if (!route?.distanceMeters || !Number.isFinite(route.distanceMeters) || route.distanceMeters < 0) {
    throw new Error('The routing service could not measure this route.');
  }
  const legs = drivingLegDistances(route.legs, stops.length - 1, route.distanceMeters);
  return {
    metres: route.distanceMeters,
    ...(legs ? { legs } : {}),
    path: (route.path ?? []).map(({ lat, lng }) => ({ lat, lng })),
    source: 'driving',
  };
}

function drivingLegDistances(
  routeLegs: google.maps.routes.RouteLeg[] | undefined, count: number, metres: number,
): number[] | undefined {
  const legs = routeLegs?.map((leg) => leg.distanceMeters);
  if (legs?.length !== count || legs.some((leg) => !Number.isInteger(leg) || leg < 0)) return undefined;

  // Google Maps can report whole metres for legs and the route total at different precision.
  let difference = metres - legs.reduce((total, leg) => total + leg, 0);
  if (!Number.isInteger(difference) || Math.abs(difference) > legs.length) return undefined;

  const adjustment = Math.sign(difference);
  for (let index = 0; index < legs.length && difference !== 0; index++) {
    if (legs[index] === 0) continue;
    legs[index] += adjustment;
    difference -= adjustment;
  }
  return difference === 0 ? legs : undefined;
}
