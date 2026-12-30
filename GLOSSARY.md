# Domain Glossary

- **Chart Configuration**: display settings for a chart, including selected indicators,
  presentation mode, palette, country order, period bounds, visibility switches and
  update-date presentation. It does not grant source publication or data-management permissions.
- **Builder Adapter**: the translation of a saved Constructor, Elementor, Gutenberg
  or YOOtheme representation into Chart Configuration without rewriting saved content.
- **Legacy Palette**: previously saved colors whose appearance is retained until an
  editor explicitly selects a preset or Custom Palette.
- **Period Model**: pure rules converting already scoped raw year/quarter records
  into display periods, annual summation groups, optional bounds and latest-period
  controls. Q4 marks a completed year; wall-clock time does not.
- **Read Adapter**: the existing analytical read module, which authorizes sources,
  queries records, applies limits and ranges, executes sums and formats responses.
  It consumes the Period Model without delegating authorization or SQL to it.
