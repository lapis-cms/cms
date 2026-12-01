# Fixture plugin

The plugin the plugin API is tested with (`tests/Feature/PluginTest.php`, E2E: `tests/e2e/plugin.spec.js`): it started as [lapis/opening-hours](https://github.com/lapis-cms/opening-hours-plugin) and lives on under its own name (`lapis/test-plugin`, `Lapis\TestPlugin`). It uses every extension point: a block type, a setting, middleware, a toolbar panel, an event handler, a data table, translations, and pages (`/opening-hours`, `/opening-hours/closed.json`), which the real plugin does not have.

It is installed as a dev dependency (a path repository), exactly like a site installs a plugin. Change it when the plugin API changes, not when the real plugin does.
