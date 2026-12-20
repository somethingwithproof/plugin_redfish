# 0016. Keep rack identity and membership in the plugin

Status: Accepted for the community plugin (2026-12-15). Pilot feedback remains open in [#15](https://github.com/somethingwithproof/plugin_redfish/issues/15).

## Context

Two sites can both have a rack called `R01`. An operator may also find `R01` and `RO1` at one site. Merging those labels automatically could put a server in the wrong power total.

## Decision

Use the plugin rack registry. A rack has a stable ID, a name unique within its Cacti site, an optional budget in watts and a minimum coverage percentage. Each device belongs to at most one rack. An explicit assignment determines which rack includes a device.

Use `host.location` only to suggest groups for review. [RackRepository::seedCandidates](../../lib/RackRepository.php) trims surrounding whitespace, ignores empty labels and groups identical labels within each site. Keep spelling variants separate in the preview. An administrator must confirm assignments. Today only the configuration apply path calls `assignHost`. The preview has no operator interface yet. Editing a location alone must never move a device.

## Consequences

The registry can represent a rack without changing Cacti core. Operators must review membership when moving hardware. The [schema](../../lib/Schema.php) enforces the site and name pair and keys membership by device. Configuration validation rejects the same device in two racks.

Run the [rack tests](../../tests/unit/collector_and_coverage_test.php) with the shared Pest harness and `--filter=rack`. They exercise preview grouping and configuration validation. The preview needs an operator interface. Validate that workflow, the mixed-access view and site naming conventions in a pilot under [#59](https://github.com/somethingwithproof/plugin_redfish/issues/59).

## Alternatives rejected

Free text permits spelling changes to alter totals. Using a site per rack loses the building grouping. Graph tree branches can include a device more than once and lack a power budget.
