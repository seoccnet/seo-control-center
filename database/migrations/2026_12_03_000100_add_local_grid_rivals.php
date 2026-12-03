<?php

declare(strict_types=1);

use SeoControlCenter\Core\Database\Connection;
use SeoControlCenter\Core\Database\Migrations\Migration;

/*
 * Share of local voice (1.8.x): the top three local pack results of each grid
 * point, taken from the Maps response the grid already reads, so a grid can
 * show how much of the neighbourhood each business holds. Grids saved before
 * this column existed read as having no rivals and measure nothing.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        foreach (['local_grids', 'local_location_grids'] as $table) {
            $exists = (int) $db->fetchValue('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, 'rivals']);
            if ($exists === 0) {
                $db->statement(sprintf('ALTER TABLE %s ADD COLUMN rivals JSON NULL AFTER positions', $table));
            }
        }
    }
};
