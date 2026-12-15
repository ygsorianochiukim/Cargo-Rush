# CargoUI

This project was generated using [Angular CLI](https://github.com/angular/angular-cli) version 21.2.7.

## Development server

To start a local development server, run:

```bash
ng serve
```

Once the server is running, open your browser and navigate to `http://localhost:4200/`. The application will automatically reload whenever you modify any of the source files.

## Google Maps

For the back-office maps, set `GOOGLE_MAPS_BROWSER_KEY` and `GOOGLE_MAPS_MAP_ID` in the CargoApi environment. Enable Maps JavaScript API, Places API (New), Routes API, and billing in the Google Cloud project. Restrict the browser key to those APIs and the CargoUI website origins, and create a JavaScript map ID. The API also serves this browser configuration to the registration page. [Google Maps setup](https://developers.google.com/maps/documentation/javascript/get-api-key)

For local testing, use `DEMO_MAP_ID` and a Google Maps Demo Key, which is available without billing for eligible personal Google accounts. [Get a Maps Demo Key](https://developers.google.com/maps/documentation/javascript/demo-key)

## Code scaffolding

Angular CLI includes powerful code scaffolding tools. To generate a new component, run:

```bash
ng generate component component-name
```

For a complete list of available schematics (such as `components`, `directives`, or `pipes`), run:

```bash
ng generate --help
```

## Building

To build the project run:

```bash
ng build
```

This will compile your project and store the build artifacts in the `dist/` directory. By default, the production build optimizes your application for performance and speed.

## Running unit tests

To execute unit tests with the [Vitest](https://vitest.dev/) test runner, use the following command:

```bash
ng test
```

## Running end-to-end tests

For end-to-end (e2e) testing, run:

```bash
ng e2e
```

Angular CLI does not come with an end-to-end testing framework by default. You can choose one that suits your needs.

## Additional Resources

For more information on using the Angular CLI, including detailed command references, visit the [Angular CLI Overview and Command Reference](https://angular.dev/tools/cli) page.
