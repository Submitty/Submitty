import VersionChoice from '../../vue/src/components/VersionChoice.vue';
import { mountWithEmitSpy } from '../support/component_test_utils';

const versions = {
    1: { points: 5, days_late: 0 },
    2: { points: 8, days_late: 2 },
};

const defaultProps = {
    activeVersion: 2,
    displayVersion: 2,
    versions,
};

describe('VersionChoice', () => {
    describe('rendering', () => {
        it('renders one option for each version', () => {
            cy.mount(VersionChoice, { props: defaultProps });

            cy.get('[data-testid="submission-version-select"] option').should('have.length', 2);
            cy.get('[data-testid="submission-version-select"] option').eq(0).should('contain', 'Version #1');
            cy.get('[data-testid="submission-version-select"] option').eq(1).should('contain', 'Version #2');
        });

        it('selects the display version even when a different version is active', () => {
            cy.mount(VersionChoice, { props: { ...defaultProps, activeVersion: 1 } });

            cy.get('[data-testid="submission-version-select"]').should('have.value', '2');
        });

        it('marks only the active version with GRADE THIS VERSION', () => {
            cy.mount(VersionChoice, { props: { ...defaultProps, activeVersion: 1 } });

            cy.get('[data-testid="submission-version-select"] option[value="1"]').should('contain', 'GRADE THIS VERSION');
            cy.get('[data-testid="submission-version-select"] option[value="2"]').should('not.contain', 'GRADE THIS VERSION');
        });

        it('adds an empty first option when there is no active version', () => {
            cy.mount(VersionChoice, { props: { ...defaultProps, activeVersion: 0, displayVersion: 0 } });

            cy.get('[data-testid="submission-version-select"] option').should('have.length', 3);
            cy.get('[data-testid="submission-version-select"] option').eq(0)
                .should('have.value', '0')
                .and('have.text', '');
            cy.get('[data-testid="submission-version-select"]').should('have.value', '0');
        });

        it('keeps the empty option and selects the displayed version when no version is active', () => {
            cy.mount(VersionChoice, { props: { ...defaultProps, activeVersion: 0, displayVersion: 2 } });

            cy.get('[data-testid="submission-version-select"] option').should('have.length', 3);
            cy.get('[data-testid="submission-version-select"] option').first()
                .should('have.value', '0')
                .and('have.text', '');
            cy.get('[data-testid="submission-version-select"]').should('have.value', '2');
        });

        it('shows the score only when totalPoints is set', () => {
            cy.mount(VersionChoice, { props: defaultProps });
            cy.get('[data-testid="submission-version-select"]').should('not.contain', 'Score:');

            cy.mount(VersionChoice, { props: { ...defaultProps, totalPoints: 10 } });
            cy.get('[data-testid="submission-version-select"] option').eq(0).should('contain', 'Score: 5 / 10');
            cy.get('[data-testid="submission-version-select"] option').eq(1).should('contain', 'Score: 8 / 10');
        });

        it('shows days late only for late versions', () => {
            cy.mount(VersionChoice, { props: defaultProps });

            cy.get('[data-testid="submission-version-select"] option').eq(0).should('not.contain', 'Days Late');
            cy.get('[data-testid="submission-version-select"] option').eq(1).should('contain', 'Days Late: 2');
        });

        it('adds the formatting to the select style', () => {
            cy.mount(VersionChoice, { props: { ...defaultProps, formatting: 'width: 200px;' } });

            cy.get('[data-testid="submission-version-select"]')
                .should('have.attr', 'style')
                .and('contain', 'width: 200px;');
        });
    });

    describe('change event', () => {
        it('emits change with the selected version number', () => {
            mountWithEmitSpy(VersionChoice, 'change', defaultProps);

            cy.get('[data-testid="submission-version-select"]').select('1');
            cy.get('@eventHandler').should('have.been.calledOnceWith', 1);
        });

        it('goes to viewVersionUrl plus the selected version when it is set', () => {
            cy.mount(VersionChoice, { props: { ...defaultProps, viewVersionUrl: '#version-' } });

            cy.get('[data-testid="submission-version-select"]').select('1');
            cy.location('hash').should('eq', '#version-1');
        });
    });
});
