<?php
/*
 * This file is part of the Digital Goods plugin for Shopclass.
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\digitalgoods;

/**
 * Accepting a file from a seller.
 *
 * The original decided whether an upload was allowed by looking at `$_FILES[…]['type']`,
 * which is a header the uploading client writes and can say anything. A PHP script
 * announced as `application/zip` passed, and was then written under its own name into a
 * directory the web server executes. That is the whole path from "attach a file to your
 * ad" to running code on the host.
 *
 * So the type is read from the bytes with fileinfo, the extension has to be one the admin
 * listed, and the two have to agree. The name the seller chose is kept only as a label.
 */
class Uploads
{
    /** Replaces is_uploaded_file() in tests; honoured only when DG_TESTING is defined. */
    public static ?\Closure $uploadedCheck = null;

    /**
     * Extensions the admin allows, normalised.
     *
     * @return string[]
     */
    public static function allowedExtensions()
    {
        $raw = (string)osc_get_preference('allowed_ext', Plugin::PREF_SECTION);
        if (trim($raw) === '') {
            $raw = Plugin::DEFAULT_EXTENSIONS;
        }

        $out = array();
        foreach (explode(',', $raw) as $ext) {
            $ext = preg_replace('/[^a-z0-9]/', '', strtolower(trim($ext)));
            if ($ext !== '') {
                $out[$ext] = true;
            }
        }

        return array_keys($out);
    }

    /**
     * Content types accepted for a given extension.
     *
     * Deliberately narrow and local to this plugin rather than read from core's mime map:
     * the question here is not "what might this extension be" but "what may be sold as a
     * download", and an entry that maps an extension to something the browser will run is
     * not wanted whatever core says about it.
     *
     * @return array<string,string[]>
     */
    public static function typeMap()
    {
        return array(
            'zip' => array('application/zip', 'application/x-zip-compressed', 'multipart/x-zip'),
            '7z'  => array('application/x-7z-compressed'),
            'gz'  => array('application/gzip', 'application/x-gzip'),
            'tgz' => array('application/gzip', 'application/x-gzip'),
            'rar' => array('application/vnd.rar', 'application/x-rar-compressed'),
            'pdf' => array('application/pdf'),
            'epub' => array('application/epub+zip'),
            'mp3' => array('audio/mpeg'),
            'wav' => array('audio/x-wav', 'audio/wav'),
            'mp4' => array('video/mp4'),
            'png' => array('image/png'),
            'jpg' => array('image/jpeg'),
            'svg' => array('image/svg+xml'),
            'txt' => array('text/plain'),
            'csv' => array('text/csv', 'text/plain'),
        );
    }

    /**
     * Check one uploaded file.
     *
     * @param string $tmpPath      the temporary path PHP wrote
     * @param string $originalName the name the browser sent
     * @param int    $size
     *
     * @return array{ok:bool,error:string,extension:string,type:string,name:string}
     */
    public static function inspect($tmpPath, $originalName, $size)
    {
        $fail = static fn ($message) => array(
            'ok' => false, 'error' => $message, 'extension' => '', 'type' => '', 'name' => '',
        );

        $uploaded = self::$uploadedCheck !== null && defined('DG_TESTING') ? (self::$uploadedCheck)($tmpPath) : is_uploaded_file($tmpPath);
        if ($tmpPath === '' || !$uploaded) {
            return $fail(__('The upload did not arrive intact.', 'digital-goods'));
        }

        $maxBytes = Plugin::maxSizeBytes();
        if ($size <= 0 || $size > $maxBytes) {
            return $fail(sprintf(
                __('Files must be %s or smaller.', 'digital-goods'),
                self::formatSize($maxBytes)
            ));
        }

        // The extension of the submitted name is a claim, checked against the allowlist —
        // it never reaches the filesystem.
        $extension = preg_replace('/[^a-z0-9]/', '', strtolower((string)pathinfo($originalName, PATHINFO_EXTENSION)));
        $allowed   = self::allowedExtensions();
        if ($extension === '' || !in_array($extension, $allowed, true)) {
            return $fail(sprintf(
                __('Only these file types are accepted: %s', 'digital-goods'),
                implode(', ', $allowed)
            ));
        }

        // What the file actually is.
        $type = '';
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $type = (string)finfo_file($finfo, $tmpPath);
                finfo_close($finfo);
            }
        }
        if ($type === '') {
            return $fail(__('The file type could not be determined.', 'digital-goods'));
        }

        $map = self::typeMap();
        if (!isset($map[$extension]) || !in_array($type, $map[$extension], true)) {
            return $fail(sprintf(
                __('That file does not look like a %s file.', 'digital-goods'),
                strtoupper($extension)
            ));
        }

        return array(
            'ok'        => true,
            'error'     => '',
            'extension' => $extension,
            'type'      => $type,
            // Kept for display only. Stripped of any path so a name like
            // "../../evil" cannot be shown as, or mistaken for, a location.
            'name'      => self::safeLabel($originalName),
        );
    }

    /**
     * A byte count in units a person reads. Core has no equivalent helper.
     *
     * @param int $bytes
     *
     * @return string
     */
    public static function formatSize($bytes)
    {
        $bytes = (int)$bytes;
        $units = array('B', 'KB', 'MB', 'GB');
        $unit  = 0;
        while ($bytes >= 1024 && $unit < count($units) - 1) {
            $bytes /= 1024;
            $unit++;
        }

        return ($bytes >= 10 || $unit === 0)
            ? round($bytes) . ' ' . $units[$unit]
            : round($bytes, 1) . ' ' . $units[$unit];
    }

    /**
     * The submitted name reduced to something safe to store and display.
     *
     * @param string $name
     *
     * @return string
     */
    public static function safeLabel($name)
    {
        $name = basename(str_replace('\\', '/', (string)$name));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
        $name = trim($name);

        if ($name === '') {
            $name = 'download';
        }

        return function_exists('mb_substr') ? mb_substr($name, 0, 190) : substr($name, 0, 190);
    }

    /**
     * Store files from a $_FILES-shaped array on a listing. No auth check: the caller decides who may.
     * Keeps the billing check and the per-listing count; no category check.
     *
     * @param int                 $itemId
     * @param array<string,mixed> $files  the array Params::getFiles() returns for a multiple input
     *
     * @return array{added: list<int>, problems: list<string>, files: list<array{name:string,id:?int,key:?string,problem:?string}>}
     *         files has one entry per file sent, in order, so a caller can name each refusal
     */
    public static function attach(int $itemId, array $files): array
    {
        $out = array('added' => array(), 'problems' => array(), 'files' => array());
        if ($itemId <= 0 || !isset($files['error']) || !is_array($files['error'])) {
            return $out;
        }

        $label = static fn ($index): string => self::safeLabel((string)($files['name'][$index] ?? ''));
        if (!Billing::itemMayAttach($itemId)) {
            foreach ($files['error'] as $index => $error) {
                if ($error !== UPLOAD_ERR_NO_FILE) {
                    $problem            = __('Attaching files to this listing has not been paid for yet.', 'digital-goods');
                    $out['problems']    = array($problem);
                    $out['files'][]     = array('name' => $label($index), 'id' => null, 'key' => null, 'problem' => $problem);
                }
            }

            return $out;
        }

        $allowance = Plugin::maxFiles() - count(Files::forItem($itemId));
        $refuse    = static function ($index, string $problem) use (&$out, $label): void {
            $out['files'][] = array('name' => $label($index), 'id' => null, 'key' => null, 'problem' => $problem);
        };

        foreach ($files['error'] as $index => $error) {
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($allowance <= 0) {
                $refuse($index, sprintf(
                    __('Only %d file(s) can be attached to a listing.', 'digital-goods'),
                    Plugin::maxFiles()
                ));
                continue;
            }
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
                $refuse($index, sprintf(__('Files must be %s or smaller.', 'digital-goods'), self::formatSize(Plugin::maxSizeBytes())));
                continue;
            }
            if ($error !== UPLOAD_ERR_OK) {
                $refuse($index, __('One of the files did not upload.', 'digital-goods'));
                continue;
            }

            $tmp     = (string)($files['tmp_name'][$index] ?? '');
            $verdict = self::inspect($tmp, (string)($files['name'][$index] ?? ''), (int)($files['size'][$index] ?? 0));
            if (!$verdict['ok']) {
                $refuse($index, $verdict['error']);
                continue;
            }

            $key = Storage::newKey($itemId, $verdict['extension']);
            if (!Storage::put($tmp, $key, $verdict['type'])) {
                $refuse($index, __('The file could not be stored.', 'digital-goods'));
                continue;
            }

            $id = (int)Files::add(array(
                'fk_i_item_id'   => $itemId,
                's_name'         => $verdict['name'],
                's_token'        => bin2hex(random_bytes(16)),
                's_key'          => $key,
                's_content_type' => $verdict['type'],
                'i_size'         => (int)$files['size'][$index],
                'dt_date'        => date('Y-m-d H:i:s'),
            ));
            $out['added'][] = $id;
            $out['files'][] = array('name' => $verdict['name'], 'id' => $id, 'key' => $key, 'problem' => null);
            $allowance--;
        }

        $problems = array();
        foreach ($out['files'] as $file) {
            if ($file['problem'] !== null) {
                $problems[] = $file['problem'];
            }
        }
        $out['problems'] = array_values(array_unique($problems));

        return $out;
    }

    /** Delete one file (bytes, then row) when it belongs to $itemId. */
    public static function detach(int $itemId, int $fileId): bool
    {
        if ($itemId <= 0 || $fileId <= 0) {
            return false;
        }

        $row = osc_db_select_one(
            'SELECT pk_i_id, s_key FROM ' . Files::table() . ' WHERE pk_i_id = ? AND fk_i_item_id = ? LIMIT 1',
            array($fileId, $itemId)
        );
        if (!is_array($row) || $row === array()) {
            return false;
        }
        self::remove($row);

        return true;
    }

    /** Delete every file of a listing, bytes then rows. */
    public static function detachItem(int $itemId): void
    {
        foreach ($itemId > 0 ? Files::forItem($itemId) : array() as $row) {
            self::remove($row);
        }
    }

    /** @param array<string,mixed> $row a file row with pk_i_id and s_key */
    private static function remove(array $row): void
    {
        Storage::delete((string)$row['s_key']);
        Files::delete((int)$row['pk_i_id']);
    }
}
