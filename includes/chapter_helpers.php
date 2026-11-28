<?php
if (!function_exists('bloodsync_chapter_options')) {
    /**
     * Returns [chapter_id => chapter_name] for every chapter except the one
     * excluded (normally the current session's own chapter_id). Now that
     * chapter_blood_requests links chapters by id rather than username, this
     * keys and excludes by id. The legacy guimaras/iloilo accounts are real
     * rows in `chapters` as of the id-based-FK migration, so no hard-coded
     * fallback list is needed here anymore.
     */
    function bloodsync_chapter_options(PDO $pdo, $exclude_chapter_id) {
        $options = [];
        try {
            $stmt = $pdo->query("SELECT id, chapter_name FROM chapters");
            foreach ($stmt->fetchAll() as $c) {
                $options[(int)$c['id']] = $c['chapter_name'];
            }
        } catch (PDOException $e) {}

        unset($options[(int)$exclude_chapter_id]);
        return $options;
    }
}
