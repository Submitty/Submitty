<?php

declare(strict_types=1);

namespace app\controllers\admin;

use app\controllers\AbstractController;
use app\entities\db\Table;
use app\exceptions\DatabaseException;
use app\libraries\database\QueryIdentifier;
use app\libraries\response\JsonResponse;
use app\libraries\response\WebResponse;
use app\libraries\routers\AccessControl;
use app\views\admin\SqlToolboxView;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Class UsersController
 * @package app\controllers\admin
 */

#[AccessControl(role: "INSTRUCTOR")]
class SqlToolboxController extends AbstractController {
    #[Route("/courses/{_semester}/{_course}/sql_toolbox", methods: ["GET"])]
    public function showToolbox(): WebResponse {
        $sql_tables = $this->core->getCourseEntityManager()->getRepository(Table::class)->findBy(
            ['schema' => 'public'],
            ['name' => 'ASC']
        );
        $foreign_keys = $this->getForeignKeys();

        // need to map to json-encodeable format
        $sql_structure_data = array_map(function ($sql_table) use ($foreign_keys) {
            $table_name = $sql_table->getName();
            return [
                'name' => $table_name,
                'columns' => array_map(function ($column) use ($foreign_keys, $table_name) {
                    $column_name = $column->getName();
                    return [
                        'name' => $column_name,
                        'type' => $column->getType(),
                        'foreign_keys' => $foreign_keys[$table_name][$column_name] ?? [],
                    ];
                }, $sql_table->getColumns()->toArray()),
            ];
        }, $sql_tables);

        $user_id = $this->core->getUser()->getId();
        $user_queries = $this->core->getQueries()->getInstructorQueries($user_id);

        return new WebResponse(
            SqlToolboxView::class,
            'showToolbox',
            $sql_structure_data,
            $user_queries
        );
    }

    /**
     * Fetch foreign key references for all public course tables, keyed by table and column name.
     *
     * @return array<string, array<string, array<int, string>>>
     */
    private function getForeignKeys(): array {
        $course_db = $this->core->getCourseDB();
        $course_db->query(
            "SELECT DISTINCT
                tc.relname AS table_name,
                src.attname AS column_name,
                fc.relname AS referenced_table,
                tgt.attname AS referenced_column
            FROM pg_constraint con
            JOIN pg_class tc ON tc.oid = con.conrelid
            JOIN pg_namespace tns ON tns.oid = tc.relnamespace
            JOIN pg_class fc ON fc.oid = con.confrelid
            JOIN pg_namespace fns ON fns.oid = fc.relnamespace
            JOIN unnest(con.conkey) WITH ORDINALITY AS src_ord(attnum, n) ON true
            JOIN pg_attribute src ON src.attrelid = con.conrelid AND src.attnum = src_ord.attnum
            JOIN unnest(con.confkey) WITH ORDINALITY AS tgt_ord(attnum, n) ON tgt_ord.n = src_ord.n
            JOIN pg_attribute tgt ON tgt.attrelid = con.confrelid AND tgt.attnum = tgt_ord.attnum
            WHERE con.contype = 'f'
                AND tns.nspname = 'public'
                AND fns.nspname = 'public'
            ORDER BY tc.relname, src.attname, fc.relname, tgt.attname"
        );

        $foreign_keys = [];
        foreach ($course_db->rows() as $row) {
            $foreign_keys[$row['table_name']][$row['column_name']][] =
                $row['referenced_table'] . '.' . $row['referenced_column'];
        }
        return $foreign_keys;
    }

    #[Route("/courses/{_semester}/{_course}/sql_toolbox", methods: ["POST"])]
    public function runQuery(): JsonResponse {
        $query = trim($_POST['sql']);

        if (QueryIdentifier::identify($query) !== QueryIdentifier::SELECT) {
            return JsonResponse::getFailResponse('Invalid query, can only run SELECT queries.');
        }

        $semiColonCount = substr_count($query, ';');
        if ($semiColonCount > 1 || ($semiColonCount === 1 && substr($query, -1) !== ';')) {
            return JsonResponse::getFailResponse('Detected multiple queries, not running.');
        }

        try {
            $this->core->getCourseDB()->beginTransaction();
            $this->core->getCourseDB()->query($query);
            return JsonResponse::getSuccessResponse($this->core->getCourseDB()->rows());
        }
        catch (DatabaseException $exc) {
            return JsonResponse::getFailResponse("Error running query: " . $exc->getMessage());
        }
        finally {
            $this->core->getCourseDB()->rollback();
        }
    }

    #[Route("/courses/{_semester}/{_course}/sql_toolbox/queries", methods: ["POST"])]
    public function saveQuery(): JsonResponse {
        $user_id = $this->core->getUser()->getId();
        $query_name = $_POST['query_name'];
        $query = $_POST['query'];

        if (trim($query_name) === '' || trim($query) === '') {
            return JsonResponse::getFailResponse("Query name or query cannot be empty");
        }

        if (strlen($query_name) > 255) {
            return JsonResponse::getFailResponse("Query name must be less than 255 characters long: " . $query_name);
        }

        $saved_row = $this->core->getQueries()->saveInstructorQueries($user_id, $query_name, $query);
        return JsonResponse::getSuccessResponse($saved_row);
    }

    #[Route("/courses/{_semester}/{_course}/sql_toolbox/queries/delete", methods: ["POST"])]
    public function deleteQuery(): JsonResponse {
        $user_id = $this->core->getUser()->getId();
        $query_id = $_POST['query_id'];

        $deleted = $this->core->getQueries()->deleteInstructorQueries($user_id, $query_id);
        if (!$deleted) {
            return JsonResponse::getFailResponse("Failed to delete the query, it may not exist or you may not be the query owner");
        }
        return JsonResponse::getSuccessResponse("Successfully deleted the query");
    }
}
