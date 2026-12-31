<?php

declare(strict_types=1);

namespace app\views\admin;

use app\views\AbstractView;

class SqlToolboxView extends AbstractView {
    /**
     * @param array<int, array{name: string, columns: array<int, array{name: string, type: string, foreign_keys: array<int, string>}>}> $sql_structure_data
     * @param array<int, array<string, mixed>> $user_queries
     */
    public function showToolbox(array $sql_structure_data, array $user_queries): string {
        $this->output->addInternalCss('table.css');
        $this->output->addBreadcrumb('SQL Toolbox');

        return $this->output->renderTwigTemplate("Vue.twig", [
            "type" => "page",
            "name" => "SqlToolboxPage",
            "args" => [
                "sqlStructureData" => $sql_structure_data,
                "userQueriesList" => $user_queries
            ]
        ]);
    }
}
