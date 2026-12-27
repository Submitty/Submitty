<script setup lang="ts">
import { computed } from 'vue';
import Popup from '../Popup.vue';

export interface MarkStats {
    section_submitter_count: number | string | null;
    total_submitter_count: number | string | null;
    is_full_grader?: boolean;
    submitter_anon_ids: Record<string, string>;
    graded_by_me_with_mark?: string[];
    graded_by_others_with_mark?: string[];
    graded_by_me_without_mark?: string[];
    graded_by_others_without_mark?: string[];
}

export interface StudentLink {
    name: string;
    url: string;
}

const props = withDefaults(
    defineProps<{
        show: boolean;
        componentTitle: string;
        markTitle: string;
        stats: MarkStats | null;
        gradedByMeWithMark?: StudentLink[];
        gradedByOthersWithMark?: StudentLink[];
        gradedByMeWithoutMark?: StudentLink[];
        gradedByOthersWithoutMark?: StudentLink[];
    }>(),
    {
        gradedByMeWithMark: () => [],
        gradedByOthersWithMark: () => [],
        gradedByMeWithoutMark: () => [],
        gradedByOthersWithoutMark: () => [],
    },
);

const emit = defineEmits<{
    close: [];
}>();

const sections = computed(() => [
    {
        key: 'with-mark',
        heading: 'Students who received this mark',
        countTestId: 'section-submitter-count',
        count: props.stats?.section_submitter_count ?? new Set([
            ...props.gradedByMeWithMark.map((student) => student.name),
            ...props.gradedByOthersWithMark.map((student) => student.name),
        ]).size,
        showTotal: !props.stats?.is_full_grader
            && props.stats !== null
            && props.stats.total_submitter_count !== null
            && props.stats.section_submitter_count !== null
            && String(props.stats.total_submitter_count) !== String(props.stats.section_submitter_count),
        totalCount: props.stats?.total_submitter_count ?? 0,
        groups: [
            { label: '1. Graded by me', testId: 'graded-by-me-with-mark', students: props.gradedByMeWithMark },
            { label: '2. Graded by others', testId: 'graded-by-others-with-mark', students: props.gradedByOthersWithMark },
        ],
    },
    {
        key: 'without-mark',
        heading: 'Students who did not receive this mark',
        countTestId: 'without-mark-submitter-count',
        count: new Set([
            ...props.gradedByMeWithoutMark.map((student) => student.name),
            ...props.gradedByOthersWithoutMark.map((student) => student.name),
        ]).size,
        showTotal: false,
        totalCount: 0,
        groups: [
            { label: '1. Graded by me', testId: 'graded-by-me-without-mark', students: props.gradedByMeWithoutMark },
            { label: '2. Graded by others', testId: 'graded-by-others-without-mark', students: props.gradedByOthersWithoutMark },
        ],
    },
]);
</script>

<template>
  <Popup
    v-if="show"
    :visible="show"
    title="Mark Statistics"
    @toggle="emit('close')"
  >
    <template #trigger>
      <span class="hidden-trigger" />
    </template>
    <div class="form-body">
      <h3>
        <span data-testid="question-title">{{ componentTitle }}</span>:
        <em data-testid="mark-title">{{ markTitle }}</em>
      </h3>
      <br>

      <template
        v-for="(section, sectionIndex) in sections"
        :key="section.key"
      >
        <hr
          v-if="sectionIndex > 0"
          class="mark-stats-divider"
        >
        <div class="mark-stats-section">
          <h4 class="mark-stats-heading">
            {{ section.heading }}
          </h4>
          <p>
            <strong>Number of submitters: </strong>
            <span :data-testid="section.countTestId">{{ section.count }}</span>
            <template v-if="section.showTotal">
              (<span data-testid="total-submitter-count">{{ section.totalCount }}</span>)
            </template>
          </p>

          <div
            v-for="group in section.groups"
            :key="group.testId"
            class="mark-stats-group"
          >
            <strong>{{ group.label }} ({{ group.students.length }}):</strong>
            <div :data-testid="group.testId">
              <template v-if="group.students.length > 0">
                <span
                  v-for="(student, index) in group.students"
                  :key="`${student.name}-${index}`"
                >
                  <a :href="student.url">{{ student.name }}</a><span
                    v-if="index < group.students.length - 1"
                    :key="`comma-${index}`"
                  >, </span>
                </span>
              </template>
              <template v-else>
                <em>None</em>
              </template>
            </div>
          </div>
        </div>
      </template>
    </div>
  </Popup>
</template>

<style scoped>
.hidden-trigger {
    display: none;
}

.mark-stats-section {
    margin-top: 10px;
}

.mark-stats-heading {
    margin: 0 0 8px;
    font-size: 1.1em;
}

.mark-stats-group {
    margin-bottom: 12px;
    margin-left: 10px;
}

.mark-stats-divider {
    border: 0;
    border-top: 1px solid var(--standard-light-gray);
    margin: 14px 0;
}
</style>
