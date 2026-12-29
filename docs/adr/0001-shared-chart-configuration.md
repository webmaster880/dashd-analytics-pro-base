# ADR 0001: Shared Chart Configuration With Storage Compatibility

Status: accepted for Stage validation, 2026-12-29.

## Context

Four chart builders and the renderer repeated changing normalization rules. A
four-digit HEX color accepted by Elementor was discarded by the renderer.
Existing widgets store different switch and palette representations.

## Decision

Use one in-process Chart Configuration module for shared rules. Keep the saved
representations and shortcode transport in explicit builder adapters. Do not
generate all builder controls from one universal UI schema. Do not migrate pages,
alter publication authorization, or merge this feature into main during Stage validation.

The interface is the test surface: verify normalized behavior and actual adapter
entrypoints, plus compare saved Stage widgets before and after deployment.

## Consequences

Default values and preset colors have one implementation. Native builder types
and labels remain in their adapters. Historical switch defaults and palette
precedence require compatibility fixtures. Source resolution, publication checks,
record dates and analytical SQL remain outside this module.
