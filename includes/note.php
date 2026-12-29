<?php

require_once(__DIR__ . '/db.php');

class Note {
    /** Habileté qui affiche mots / fautes et calcule la note. */
    const WRITING_ERROR_SKILL_NAME = "Pourcentage d'erreurs";

    public static function isWritingErrorSkill($skill) {
        if (!is_array($skill) || !isset($skill['name'])) {
            return false;
        }
        return trim((string) $skill['name']) === self::WRITING_ERROR_SKILL_NAME;
    }

    public static function scaleOptions() {
        return [
            '5' => '5 — De manière exemplaire',
            '4' => '4 — Bien',
            '3' => '3 — Maladroitement',
            '2' => '2 — De manière insuffisante',
            '1' => '1 — Non acquis',
            'ne' => 'N/E',
        ];
    }

    /**
     * Bornes exclusives du taux de fautes (%) → note.
     * rate < borne → cette note ; au-delà de la dernière borne → 1.
     * Ajuster ici pour recalibrer l’échelle.
     */
    public static function writingErrorThresholds() {
        return [
            5 => 1.9,
            4 => 3.7,
            3 => 5.1,
            2 => 7.1,
        ];
    }

    public static function noteFromWritingRate($rate) {
        foreach (self::writingErrorThresholds() as $note => $upper) {
            if ($rate < $upper) {
                return (int) $note;
            }
        }
        return 1;
    }

    /**
     * Moyenne des taux de fautes (%) par tâche (chaque tâche a le même poids).
     * Ignore les lignes sans word_count / error_count valides.
     */
    public static function errorRateAverageForStudentSkill($studentId, $skillId, $termId = 0) {
        $db = DB::getConnection();

        $sql = 'SELECT AVG((sn.error_count * 100.0) / sn.word_count) AS avg_rate
                FROM student_notes sn
                INNER JOIN tasks t ON t.id = sn.task_id
                INNER JOIN task_skills ts ON ts.task_id = t.id AND ts.skill_id = sn.skill_id
                WHERE sn.student_id = :student_id
                  AND sn.skill_id = :skill_id
                  AND sn.word_count > 0
                  AND sn.error_count IS NOT NULL
                  AND t.deleted_at IS NULL';

        $params = [
            'student_id' => $studentId,
            'skill_id' => $skillId,
        ];

        if ($termId > 0) {
            $sql .= ' AND t.term_id = :term_id';
            $params['term_id'] = $termId;
        }

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['avg_rate'] === null) {
            return null;
        }
        return round((float) $row['avg_rate'], 1);
    }

    /**
     * Taux moyens de fautes (%) par élève pour une habileté.
     * Retourne [student_id => float]
     */
    public static function errorRateAveragesForGroupSkill($userId, $groupId, $skillId, $termId = 0) {
        $db = DB::getConnection();

        $sql = 'SELECT sn.student_id,
                       AVG((sn.error_count * 100.0) / sn.word_count) AS avg_rate
                FROM student_notes sn
                INNER JOIN students st ON st.id = sn.student_id
                INNER JOIN tasks t ON t.id = sn.task_id
                INNER JOIN task_skills ts ON ts.task_id = t.id AND ts.skill_id = sn.skill_id
                WHERE st.user_id = :user_id
                  AND st.group_id = :group_id
                  AND st.deleted_at IS NULL
                  AND t.user_id = :task_user_id
                  AND t.deleted_at IS NULL
                  AND sn.skill_id = :skill_id
                  AND sn.word_count > 0
                  AND sn.error_count IS NOT NULL';

        $params = [
            'user_id' => $userId,
            'group_id' => $groupId,
            'task_user_id' => $userId,
            'skill_id' => $skillId,
        ];

        if ($termId > 0) {
            $sql .= ' AND t.term_id = :term_id';
            $params['term_id'] = $termId;
        }

        $sql .= ' GROUP BY sn.student_id';

        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(int) $row['student_id']] = round((float) $row['avg_rate'], 1);
        }
        return $result;
    }

    /**
     * @return array{0: ?int, 1: ?int}|false  [word_count, error_count] ou false si invalide
     */
    public static function parseWritingCounts($wordCount, $errorCount) {
        $wordRaw = $wordCount === null ? '' : trim((string) $wordCount);
        $errorRaw = $errorCount === null ? '' : trim((string) $errorCount);

        if ($wordRaw === '' && $errorRaw === '') {
            return [null, null];
        }

        if ($wordRaw === '' || $errorRaw === '') {
            return false;
        }
        if (!ctype_digit($wordRaw) || !ctype_digit($errorRaw)) {
            return false;
        }

        $words = (int) $wordRaw;
        $errors = (int) $errorRaw;
        if ($words < 1 || $errors < 0) {
            return false;
        }

        return [$words, $errors];
    }

    public static function parseInput($value) {
        if ($value === '' || $value === null) {
            return 'clear';
        }
        if ($value === 'ne') {
            return null;
        }
        if ($value === 'plagiat') {
            return 1;
        }
        $note = (int) $value;
        if ($note < 1 || $note > 5) {
            return false;
        }
        return $note;
    }

    public static function save($studentId, $taskId, $skillId, $note, $wordCount = null, $errorCount = null) {
        $db = DB::getConnection();

        if ($note === 'clear') {
            $stmt = $db->prepare(
                'DELETE FROM student_notes
                 WHERE student_id = :student_id AND task_id = :task_id AND skill_id = :skill_id'
            );
            $stmt->execute([
                'student_id' => $studentId,
                'task_id' => $taskId,
                'skill_id' => $skillId,
            ]);
            return true;
        }

        $stmt = $db->prepare(
            'INSERT INTO student_notes (student_id, task_id, skill_id, word_count, error_count, note)
             VALUES (:student_id, :task_id, :skill_id, :word_count, :error_count, :note)
             ON DUPLICATE KEY UPDATE
                note = VALUES(note),
                word_count = VALUES(word_count),
                error_count = VALUES(error_count)'
        );
        $stmt->execute([
            'student_id' => $studentId,
            'task_id' => $taskId,
            'skill_id' => $skillId,
            'word_count' => $wordCount,
            'error_count' => $errorCount,
            'note' => $note,
        ]);
        return true;
    }

    public static function averageForStudentSkill($studentId, $skillId, $termId) {
        $db = DB::getConnection();

        $stmt = $db->prepare(
            'SELECT
                AVG(sn.note) AS average,
                SUM(CASE WHEN sn.note IS NULL THEN 1 ELSE 0 END) AS ne_count,
                SUM(CASE WHEN sn.note IS NOT NULL THEN 1 ELSE 0 END) AS note_count
             FROM student_notes sn
             INNER JOIN tasks t ON t.id = sn.task_id
             INNER JOIN task_skills ts ON ts.task_id = t.id AND ts.skill_id = sn.skill_id
             WHERE sn.student_id = :student_id
               AND sn.skill_id = :skill_id
               AND t.term_id = :term_id
               AND t.deleted_at IS NULL'
        );
        $stmt->execute([
            'student_id' => $studentId,
            'skill_id' => $skillId,
            'term_id' => $termId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || ((int) $row['note_count'] === 0 && (int) $row['ne_count'] === 0)) {
            return null;
        }
        if ((int) $row['note_count'] === 0) {
            return 'N/E';
        }
        return round((float) $row['average'], 1);
    }

    /**
     * Moyennes / N/E par élève et habileté pour les tâches d'une étape.
     * Retourne [student_id => [skill_id => number|'N/E']]
     */
    public static function averagesBySkillForTerm($userId, $groupId, $termId, $competencyId = 0) {
        $db = DB::getConnection();

        $sql = 'SELECT sn.student_id, sn.skill_id,
                       AVG(sn.note) AS average,
                       SUM(CASE WHEN sn.note IS NULL THEN 1 ELSE 0 END) AS ne_count,
                       SUM(CASE WHEN sn.note IS NOT NULL THEN 1 ELSE 0 END) AS note_count
                FROM student_notes sn
                INNER JOIN students st ON st.id = sn.student_id
                INNER JOIN tasks t ON t.id = sn.task_id
                INNER JOIN task_skills ts ON ts.task_id = t.id AND ts.skill_id = sn.skill_id
                INNER JOIN skills sk ON sk.id = sn.skill_id
                WHERE st.user_id = :user_id
                  AND st.group_id = :group_id
                  AND st.deleted_at IS NULL
                  AND t.user_id = :task_user_id
                  AND t.deleted_at IS NULL
                  AND t.term_id = :term_id
                  AND sk.user_id = :skill_user_id
                  AND sk.deleted_at IS NULL';

        $params = [
            'user_id' => $userId,
            'group_id' => $groupId,
            'task_user_id' => $userId,
            'term_id' => $termId,
            'skill_user_id' => $userId,
        ];

        if ($competencyId > 0) {
            $sql .= ' AND EXISTS (
                SELECT 1 FROM skill_competencies sc
                WHERE sc.skill_id = sn.skill_id AND sc.competency_id = :competency_id
            )';
            $params['competency_id'] = $competencyId;
        }

        $sql .= ' GROUP BY sn.student_id, sn.skill_id';

        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $studentId = (int) $row['student_id'];
            $skillId = (int) $row['skill_id'];
            if (!isset($result[$studentId])) {
                $result[$studentId] = [];
            }
            if ((int) $row['note_count'] > 0) {
                $result[$studentId][$skillId] = round((float) $row['average'], 1);
            } else {
                $result[$studentId][$skillId] = 'N/E';
            }
        }
        return $result;
    }

    /**
     * Notes par élève, tâche et habileté.
     * Retourne [student_id => [task_id => [skill_id => note]]]
     */
    public static function notesByTaskForSkill($userId, $groupId, $skillId = 0, $termId = 0) {
        $db = DB::getConnection();

        $sql = 'SELECT sn.student_id, sn.task_id, sn.skill_id, sn.note
                FROM student_notes sn
                INNER JOIN students st ON st.id = sn.student_id
                INNER JOIN tasks t ON t.id = sn.task_id
                WHERE st.user_id = :user_id
                  AND st.group_id = :group_id
                  AND st.deleted_at IS NULL
                  AND t.user_id = :task_user_id
                  AND t.deleted_at IS NULL';

        $params = [
            'user_id' => $userId,
            'group_id' => $groupId,
            'task_user_id' => $userId,
        ];

        if ($skillId > 0) {
            $sql .= ' AND sn.skill_id = :skill_id';
            $params['skill_id'] = $skillId;
        }

        if ($termId > 0) {
            $sql .= ' AND t.term_id = :term_id';
            $params['term_id'] = $termId;
        }

        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $studentId = (int) $row['student_id'];
            $taskId = (int) $row['task_id'];
            $rowSkillId = (int) $row['skill_id'];
            if (!isset($result[$studentId])) {
                $result[$studentId] = [];
            }
            if (!isset($result[$studentId][$taskId])) {
                $result[$studentId][$taskId] = [];
            }
            $result[$studentId][$taskId][$rowSkillId] = $row['note'] === null ? null : (int) $row['note'];
        }
        return $result;
    }

    public static function detailsForStudentSkill($userId, $studentId, $skillId, $termId) {
        $db = DB::getConnection();

        $stmt = $db->prepare(
            'SELECT t.id AS task_id,
                    t.name AS task_name,
                    sn.note,
                    sn.word_count,
                    sn.error_count,
                    (sn.student_id IS NOT NULL) AS has_note
             FROM tasks t
             INNER JOIN task_skills ts ON ts.task_id = t.id
             LEFT JOIN student_notes sn
               ON sn.task_id = t.id
              AND sn.skill_id = ts.skill_id
              AND sn.student_id = :student_id
             WHERE t.user_id = :user_id
               AND t.deleted_at IS NULL
               AND t.term_id = :term_id
               AND ts.skill_id = :skill_id
             ORDER BY t.name ASC'
        );
        $stmt->execute([
            'student_id' => $studentId,
            'user_id' => $userId,
            'term_id' => $termId,
            'skill_id' => $skillId,
        ]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function successRatesByTask($groupId, array $taskIds) {
        $taskIds = array_values(array_unique(array_map('intval', $taskIds)));
        $result = [];
        foreach ($taskIds as $taskId) {
            $result[$taskId] = null;
        }
        if (empty($taskIds)) {
            return $result;
        }
        $db = DB::getConnection();
        $placeholders = [];
        $params = ['group_id' => $groupId];
        foreach ($taskIds as $i => $taskId) {
            $key = 'task_' . $i;
            $placeholders[] = ':' . $key;
            $params[$key] = $taskId;
        }
        $stmt = $db->prepare(
            'SELECT sn.task_id,
                    SUM(CASE WHEN sn.note >= 3 THEN 1 ELSE 0 END) AS success_count,
                    SUM(CASE WHEN sn.note IS NOT NULL THEN 1 ELSE 0 END) AS note_count
            FROM student_notes sn
            INNER JOIN students st ON st.id = sn.student_id
            WHERE sn.task_id IN (' . implode(', ', $placeholders) . ')
            AND st.group_id = :group_id
            AND st.deleted_at IS NULL
            GROUP BY sn.task_id'
        );
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $noteCount = (int) $row['note_count'];
            if ($noteCount === 0) {
                continue;
            }
            $result[(int) $row['task_id']] = (int) round(100 * (int) $row['success_count'] / $noteCount);
        }
        return $result;
    }
}
