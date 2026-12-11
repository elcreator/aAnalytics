<?php

return [
    'module_name' => 'Analytics',
    'module_placeholder' => 'aAnalytics is installed. The dashboard arrives in a later release.',

    'permissions_group' => 'aAnalytics',
    'permission_view' => 'View analytics',
    'permission_security' => 'View security signals and actors',
    'permission_manage' => 'Manage analytics settings and security responses',

    'queue_worker_title' => 'aAnalytics jobs',
    'queue_worker_description' => 'Background jobs of aAnalytics: rollups, pruning and scoring.',
    'queue_unknown_job' => 'Unknown aAnalytics job ":job".',
    'queue_stask_missing' => 'The queue driver is set to sTask, but sTask is not installed.',
    'queue_system_missing' => 'The CMS task queue is not available.',

    'salt_created' => 'Salt for :day created; :deleted older salt(s) deleted, :sessions idle session(s) purged.',
    'salt_kept' => 'Salt for :day already exists; :deleted older salt(s) deleted, :sessions idle session(s) purged.',
    'salt_tables_missing' => 'The aAnalytics tables are missing. Run the migrations first.',

    'rollup_done' => 'Rollups: :days site-day(s) recomputed, :rows row(s) written.',
    'prune_table' => ':table: rows before :cutoff removed (:rows row(s), :partitions partition(s)).',
    'prune_skipped' => ':table: skipped until the first rollup pass.',
    'partitions_unsupported' => 'Partitions need MySQL or MariaDB; pruning uses batched DELETE on this database.',
    'partitions_created' => ':table: partitioned by day.',
    'partitions_extended' => ':table: partitions added.',
    'partitions_current' => ':table: partitions are current.',
    'partitions_skipped' => ':table: holds rows and is not partitioned; run aa:partitions --init to convert it (rewrites the table).',
    'erase_cookieless' => 'Cookie mode is off: visitor hashes rotate daily and cannot be traced back to a person, so there is nothing to erase.',
    'erase_invalid' => 'Give the visitor id as 16 hexadecimal characters: --visitor=0123456789abcdef',
    'erase_done' => 'Erased :hits hit(s), :events event(s), :sessions session(s), :identities identity link(s); :days rollup day(s) recomputed.',
];
