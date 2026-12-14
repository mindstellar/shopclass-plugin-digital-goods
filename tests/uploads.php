<?php
/*
 * This file is part of the Digital Goods plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Uploads::attach() and detach(): what is stored, what is refused, and that a file of
 * another listing cannot be deleted. The database is a small in-memory fake.
 *
 * Usage:  php tests/uploads.php
 */

declare(strict_types=1);

namespace mindstellar\billing {
    class ItemUpgradeStore
    {
        public static function has(int $itemId, string $feature): bool
        {
            return in_array($itemId, $GLOBALS['dg']['paid'], true);
        }
    }
}

namespace {
    use mindstellar\digitalgoods\Files;
    use mindstellar\digitalgoods\Storage;
    use mindstellar\digitalgoods\Uploads;

    define('ABS_PATH', dirname(__DIR__) . '/');
    define('DB_TABLE_PREFIX', 'oc_');
    $root = sys_get_temp_dir() . '/dg_uploads_' . getmypid();
    define('CONTENT_PATH', $root . '/oc-content/');
    define('UPLOADS_PATH', CONTENT_PATH . 'uploads/');
    mkdir(UPLOADS_PATH, 0755, true);

    $GLOBALS['dg'] = array('rows' => array(), 'next' => 1, 'prefs' => array('max_files' => '2', 'max_mb' => '1', 'require_purchase' => '0'), 'paid' => array());

    function __($text, $domain = '')
    {
        return $text;
    }

    function osc_get_preference($name, $section = '')
    {
        return $GLOBALS['dg']['prefs'][$name] ?? '';
    }

    function osc_register_billing_feature()
    {
    }

    class FakeTable
    {
        private array $where = array();

        public function where(string $col, $val): self
        {
            $this->where[$col] = $val;

            return $this;
        }

        public function orderBy($c, $d): self
        {
            return $this;
        }

        public function get(): array
        {
            return array_values(array_filter($GLOBALS['dg']['rows'], function ($r) {
                foreach ($this->where as $c => $v) {
                    if ((int)$r[$c] !== (int)$v) {
                        return false;
                    }
                }

                return true;
            }));
        }

        public function insert(array $row): int
        {
            $id = $GLOBALS['dg']['next']++;
            $GLOBALS['dg']['rows'][$id] = array('pk_i_id' => $id) + $row;

            return $id;
        }
    }

    function osc_db_table(string $t): FakeTable
    {
        return new FakeTable();
    }

    function osc_db_select_one(string $sql, array $args = array())
    {
        $row = $GLOBALS['dg']['rows'][$args[0]] ?? null;

        return ($row !== null && (int)$row['fk_i_item_id'] === (int)$args[1]) ? $row : null;
    }

    function osc_db_execute(string $sql, array $args = array())
    {
        unset($GLOBALS['dg']['rows'][$args[0]]);
    }

    require_once ABS_PATH . 'src/Plugin.php';
    require_once ABS_PATH . 'src/Files.php';
    require_once ABS_PATH . 'src/Storage.php';
    require_once ABS_PATH . 'src/Billing.php';
    require_once ABS_PATH . 'src/Uploads.php';
    require_once __DIR__ . '/lib/harness.php';

    Uploads::$uploadedCheck = static fn (string $p): bool => is_file($p);

    function make_upload(string $name, string $bytes): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'dg_up_');
        file_put_contents($tmp, $bytes);

        return array('name' => $name, 'tmp' => $tmp, 'size' => strlen($bytes));
    }

    function files_array(array ...$ups): array
    {
        $f = array('name' => array(), 'tmp_name' => array(), 'size' => array(), 'error' => array());
        foreach ($ups as $u) {
            $f['name'][]     = $u['name'];
            $f['tmp_name'][] = $u['tmp'];
            $f['size'][]     = $u['size'];
            $f['error'][]    = UPLOAD_ERR_OK;
        }

        return $f;
    }

    $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
    

    harness_section('attach stores a good file');
    $r = Uploads::attach(5, files_array(make_upload('guide.pdf', $pdf)));
    pin('one id returned', 1, count($r['added']));
    pin('no problems', array(), $r['problems']);
    pin('one row on the listing', 1, count(Files::forItem(5)));
    $row = Files::forItem(5)[0];
    check('the bytes are stored', Storage::localPath($row['s_key']) !== '');

    harness_section('attach refuses bad files');
    $before = count($GLOBALS['dg']['rows']);
    $r = Uploads::attach(6, files_array(make_upload('run.php', '<?php echo 1;')));
    pin('a wrong type adds nothing', array(), $r['added']);
    check('and says why', count($r['problems']) === 1);

    $r = Uploads::attach(6, files_array(make_upload('fake.pdf', 'not really a pdf')));
    pin('a fake pdf adds nothing', array(), $r['added']);

    $GLOBALS['dg']['prefs']['max_mb'] = '1';
    $r = Uploads::attach(6, files_array(make_upload('big.txt', str_repeat('a', 1024 * 1024 + 10))));
    pin('a file over the size adds nothing', array(), $r['added']);
    check('and says why (size)', count($r['problems']) === 1);
    pin('no rows were added to listing 6', 0, count(Files::forItem(6)));

    harness_section('per-listing count');
    $r = Uploads::attach(7, files_array(make_upload('a.pdf', $pdf), make_upload('b.pdf', $pdf), make_upload('c.pdf', $pdf)));
    pin('only two fit', 2, count($r['added']));
    check('the rest is reported', count($r['problems']) === 1);
    $r = Uploads::attach(7, files_array(make_upload('d.pdf', $pdf)));
    pin('a full listing takes nothing more', array(), $r['added']);

    harness_section('unpaid listing');
    $GLOBALS['dg']['prefs']['require_purchase'] = '1';
    $r = Uploads::attach(8, files_array(make_upload('a.pdf', $pdf)));
    pin('unpaid: nothing stored', array(), $r['added']);
    pin('unpaid: no row', 0, count(Files::forItem(8)));
    check('unpaid: a problem is reported', count($r['problems']) === 1);
    $GLOBALS['dg']['paid'][] = 8;
    $r = Uploads::attach(8, files_array(make_upload('a.pdf', $pdf)));
    pin('paid: stored', 1, count($r['added']));
    $GLOBALS['dg']['prefs']['require_purchase'] = '0';

    harness_section('detach');
    $mine = Files::forItem(5)[0];
    pin('another listing cannot delete it', false, Uploads::detach(99, (int)$mine['pk_i_id']));
    pin('the row is still there', 1, count(Files::forItem(5)));
    pin('an unknown id is refused', false, Uploads::detach(5, 12345));
    pin('its own listing deletes it', true, Uploads::detach(5, (int)$mine['pk_i_id']));
    pin('the row is gone', 0, count(Files::forItem(5)));
    pin('and the bytes', '', Storage::localPath($mine['s_key']));

    exit(harness_result());
}
