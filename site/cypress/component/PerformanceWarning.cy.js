import PerformanceWarning from '../../vue/src/components/PerformanceWarning.vue';

describe('PerformanceWarning', () => {
    const warning = '#performance-warning-system-message';
    const dismiss = '#close-performance-warning-system-message';
    const queries = {
        submittyQueries: ['SELECT 1', 'SELECT 2'],
        courseQueries: ['SELECT 3', 'SELECT 4', 'SELECT 5'],
    };

    it('does not render when the warning is disabled', () => {
        cy.mount(PerformanceWarning, {
            props: { ...queries, performanceWarning: false },
        });

        cy.get(warning).should('not.exist');
    });

    it('shows the combined number of Submitty and course queries', () => {
        cy.mount(PerformanceWarning, {
            props: { ...queries, performanceWarning: true },
        });

        cy.get(warning).should('be.visible').and('contain.text', '5 queries executed.');
    });

    it('removes the warning when dismissed', () => {
        cy.mount(PerformanceWarning, {
            props: { ...queries, performanceWarning: true },
        });

        cy.get(warning).should('be.visible');
        cy.get(dismiss).click();
        cy.get(warning).should('not.exist');
    });
});
