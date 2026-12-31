<script setup lang="ts">
import type { SqlTableSchema } from '@/ts/sql-toolbox';

const { data } = defineProps<{
    data: SqlTableSchema[];
}>();

function toggle(event: MouseEvent) {
    const element = (event.target as HTMLElement).nextElementSibling as HTMLElement;
    if (element) {
        element.hidden = element.hidden ? false : true;
    }
}
</script>

<template>
  <div class="database-schema">
    <button
      id="sql-database-schema"
      class="btn btn-primary"
      @click="toggle"
    >
      Database Schema Documentation
    </button>
    <div
      id="sql-database-schema-content"
      hidden
    >
      <p>Click on each table to see columns</p>
      <ul class="columns-list">
        <li
          v-for="row in data"
          :key="row.name"
        >
          <a
            class="sql-database-table"
            @click="toggle"
          >
            {{ row.name }}
          </a>
          <div
            class="sql-database-columns"
            hidden
          >
            <ul class="columns-list">
              <li
                v-for="column in row.columns"
                :key="column.name"
              >
                {{ column.name }} - {{ column.type }}{{ column.foreign_keys.length > 0 ? ` (FK: ${column.foreign_keys.join(', ')})` : '' }}
              </li>
            </ul>
          </div>
        </li>
      </ul>
    </div>
  </div>
</template>

<style scoped>
#query-results-table {
  overflow-x: auto;
}

.columns-list {
  margin-left: 15px
}
</style>
