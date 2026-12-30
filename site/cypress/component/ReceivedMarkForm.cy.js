import ReceivedMarkForm from '../../vue/src/components/ta_grading/ReceivedMarkForm.vue';

function makeStats(overrides = {}) {
    return {
        section_submitter_count: 2,
        total_submitter_count: 10,
        is_full_grader: false,
        submitter_anon_ids: {},
        ...overrides,
    };
}

describe('ReceivedMarkForm', () => {
    describe('rendering', () => {
        beforeEach(() => {
            cy.mount(ReceivedMarkForm, {
                props: {
                    show: true,
                    componentTitle: 'Question 1',
                    markTitle: 'Partial Credit',
                    stats: makeStats(),
                    gradedByMeWithMark: [
                        { name: 'student1', url: '/grade?who_id=student1' },
                    ],
                    gradedByOthersWithMark: [
                        { name: 'student2', url: '/grade?who_id=student2' },
                    ],
                    gradedByMeWithoutMark: [
                        { name: 'student3', url: '/grade?who_id=student3' },
                        { name: 'student4', url: '/grade?who_id=student4' },
                    ],
                    gradedByOthersWithoutMark: [],
                },
            });
        });

        it('shows component title and mark title', () => {
            cy.get('[data-testid="question-title"]').should('have.text', 'Question 1');
            cy.get('[data-testid="mark-title"]').should('have.text', 'Partial Credit');
        });

        it('shows clear headings without "different mark" wording', () => {
            cy.contains('h4', 'Students who received this mark').should('be.visible');
            cy.contains('h4', 'Students who did not receive this mark').should('be.visible');
            cy.contains('different mark', { matchCase: false }).should('not.exist');
        });

        it('shows submitter counts and ensures component counts are removed', () => {
            cy.get('[data-testid="section-submitter-count"]').should('have.text', '2');
            cy.get('[data-testid="total-submitter-count"]').should('have.text', '10');
            cy.get('[data-testid="without-mark-submitter-count"]').should('have.text', '2');
            cy.get('[data-testid="section-graded-component-count"]').should('not.exist');
            cy.get('[data-testid="total-graded-component-count"]').should('not.exist');
            cy.get('[data-testid="section-total-component-count"]').should('not.exist');
            cy.get('[data-testid="total-total-component-count"]').should('not.exist');
        });

        it('displays combined count for full-access instructors', () => {
            cy.mount(ReceivedMarkForm, {
                props: {
                    show: true,
                    componentTitle: 'Question 1',
                    markTitle: 'Full Credit',
                    stats: makeStats({
                        section_submitter_count: 1,
                        total_submitter_count: 1,
                        is_full_grader: true,
                    }),
                    gradedByMeWithMark: [
                        { name: 'student1', url: '/grade?who_id=student1' },
                    ],
                    gradedByOthersWithMark: [],
                    gradedByMeWithoutMark: [
                        { name: 'student2', url: '/grade?who_id=student2' },
                        { name: 'student3', url: '/grade?who_id=student3' },
                    ],
                    gradedByOthersWithoutMark: [],
                },
            });
            cy.get('[data-testid="section-submitter-count"]').should('have.text', '1');
            cy.get('[data-testid="without-mark-submitter-count"]').should('have.text', '2');
            cy.get('[data-testid="total-submitter-count"]').should('not.exist');
        });

        it('renders categorized student lists across both sections', () => {
            cy.get('[data-testid="graded-by-me-with-mark"]').within(() => {
                cy.contains('a', 'student1').should('have.attr', 'href', '/grade?who_id=student1');
            });
            cy.get('[data-testid="graded-by-others-with-mark"]').within(() => {
                cy.contains('a', 'student2').should('have.attr', 'href', '/grade?who_id=student2');
            });
            cy.get('[data-testid="graded-by-me-without-mark"]').within(() => {
                cy.contains('a', 'student3').should('be.visible');
                cy.contains('a', 'student4').should('be.visible');
            });
            cy.get('[data-testid="graded-by-others-without-mark"]').within(() => {
                cy.contains('em', 'None').should('be.visible');
            });
        });

        it('deduplicates submitter counts when peer graders overlap', () => {
            cy.mount(ReceivedMarkForm, {
                props: {
                    show: true,
                    componentTitle: 'Peer Q1',
                    markTitle: 'Full Credit',
                    stats: makeStats({
                        section_submitter_count: 1,
                        total_submitter_count: 1,
                        is_full_grader: true,
                    }),
                    gradedByMeWithMark: [
                        { name: 'student1', url: '/grade?who_id=student1' },
                    ],
                    gradedByOthersWithMark: [
                        { name: 'student1', url: '/grade?who_id=student1' },
                    ],
                    gradedByMeWithoutMark: [
                        { name: 'student2', url: '/grade?who_id=student2' },
                    ],
                    gradedByOthersWithoutMark: [
                        { name: 'student2', url: '/grade?who_id=student2' },
                    ],
                },
            });
            cy.get('[data-testid="section-submitter-count"]').should('have.text', '1');
            cy.get('[data-testid="without-mark-submitter-count"]').should('have.text', '1');
        });
    });

    describe('stats default values', () => {
        it('shows zeros and None when stats fields are null', () => {
            cy.mount(ReceivedMarkForm, {
                props: {
                    show: true,
                    componentTitle: 'Q1',
                    markTitle: 'Full Credit',
                    stats: {
                        section_submitter_count: null,
                        total_submitter_count: null,
                        submitter_anon_ids: {},
                    },
                },
            });
            cy.get('[data-testid="section-submitter-count"]').should('have.text', '0');
            cy.get('[data-testid="without-mark-submitter-count"]').should('have.text', '0');
            cy.get('[data-testid="total-submitter-count"]').should('not.exist');
            cy.get('[data-testid="graded-by-me-with-mark"]').should('contain.text', 'None');
            cy.get('[data-testid="graded-by-others-with-mark"]').should('contain.text', 'None');
            cy.get('[data-testid="graded-by-me-without-mark"]').should('contain.text', 'None');
            cy.get('[data-testid="graded-by-others-without-mark"]').should('contain.text', 'None');
        });

        it('falls back to deduplicated with-mark student count when section count is null', () => {
            cy.mount(ReceivedMarkForm, {
                props: {
                    show: true,
                    componentTitle: 'Q1',
                    markTitle: 'Full Credit',
                    stats: {
                        section_submitter_count: null,
                        total_submitter_count: null,
                        submitter_anon_ids: {},
                    },
                    gradedByMeWithMark: [
                        { name: 'student1', url: '/grade?who_id=student1' },
                    ],
                    gradedByOthersWithMark: [
                        { name: 'student1', url: '/grade?who_id=student1' },
                        { name: 'student2', url: '/grade?who_id=student2' },
                    ],
                },
            });
            cy.get('[data-testid="section-submitter-count"]').should('have.text', '2');
            cy.get('[data-testid="total-submitter-count"]').should('not.exist');
        });

        it('shows zeros when stats prop is null', () => {
            cy.mount(ReceivedMarkForm, {
                props: {
                    show: true,
                    componentTitle: 'Q1',
                    markTitle: 'Full Credit',
                    stats: null,
                },
            });
            cy.get('[data-testid="section-submitter-count"]').should('have.text', '0');
            cy.get('[data-testid="without-mark-submitter-count"]').should('have.text', '0');
            cy.get('[data-testid="total-submitter-count"]').should('not.exist');
        });

        it('does not render popup content when show is false', () => {
            cy.mount(ReceivedMarkForm, {
                props: {
                    show: false,
                    componentTitle: 'Q1',
                    markTitle: 'Full Credit',
                    stats: makeStats(),
                },
            });
            cy.get('[data-testid="question-title"]').should('not.exist');
        });

        it('emits close when the popup close button is clicked', () => {
            const onClose = cy.stub().as('onClose');
            cy.mount(ReceivedMarkForm, {
                props: {
                    show: true,
                    componentTitle: 'Q1',
                    markTitle: 'Full Credit',
                    stats: makeStats(),
                    onClose,
                },
            });
            cy.get('[data-testid="close-button"]').click();
            cy.get('@onClose').should('have.been.calledOnce');
        });
    });
});
