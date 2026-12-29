import ManageSqlQuery from '../../vue/src/components/sql_toolbox/ManageSqlQuery.vue';
import { mountWithEmitSpy } from '../support/component_test_utils';

const defaultProps = {
    queries: [
        { id: 4, query_name: 'All users', query: 'SELECT * FROM users' },
        { id: 7, query_name: 'All teams', query: 'SELECT * FROM teams' },
    ],
};

describe('ManageSqlQuery', () => {
    describe('saved queries popup', () => {
        it('lists the name and text of every saved query', () => {
            cy.mount(ManageSqlQuery, { props: defaultProps });

            cy.get('[data-testid="popup-window"]').should('not.exist');
            cy.get('[data-testid="saved-queries-btn"]').click();
            cy.get('[data-testid="saved-query"]').should('have.length', 2);
            cy.get('[data-testid="saved-query"]').eq(0)
                .should('contain', 'All users')
                .and('contain', 'SELECT * FROM users');
            cy.get('[data-testid="saved-query"]').eq(1)
                .should('contain', 'All teams')
                .and('contain', 'SELECT * FROM teams');
        });

        it('shows a message instead of the list when there are no saved queries', () => {
            cy.mount(ManageSqlQuery, { props: { queries: [] } });

            cy.get('[data-testid="saved-queries-btn"]').click();
            cy.get('[data-testid="no-saved-queries"]').should('be.visible');
            cy.get('[data-testid="saved-query"]').should('not.exist');
        });

        it('closes without adding a query when Close is clicked', () => {
            mountWithEmitSpy(ManageSqlQuery, 'addCurrentQuery', defaultProps);

            cy.get('[data-testid="saved-queries-btn"]').click();
            cy.get('[data-testid="popup-close-button"]').click();
            cy.get('[data-testid="popup-window"]').should('not.exist');
            cy.get('@eventHandler').should('not.have.been.called');
        });
    });

    it('emits the text of the chosen query and closes the popup when Add is clicked', () => {
        mountWithEmitSpy(ManageSqlQuery, 'addCurrentQuery', defaultProps);

        cy.get('[data-testid="saved-queries-btn"]').click();
        cy.get('[data-testid="add-saved-query"]').eq(1).click();
        cy.get('@eventHandler').should('have.been.calledOnceWith', 'SELECT * FROM teams');
        cy.get('[data-testid="popup-window"]').should('not.exist');
    });

    describe('deleting a query', () => {
        beforeEach(() => {
            cy.window().then((win) => {
                win.document.body.dataset.courseUrl = '/test';
                win.document.body.dataset.csrfToken = 'test-token';
                win.displaySuccessMessage = cy.stub().as('displaySuccessMessage');
                win.displayErrorMessage = cy.stub().as('displayErrorMessage');
            });
            mountWithEmitSpy(ManageSqlQuery, 'deleteSavedQuery', defaultProps);
            cy.get('[data-testid="saved-queries-btn"]').click();
        });

        it('sends the chosen query id and emits it once the server confirms', () => {
            cy.intercept('POST', '/test/sql_toolbox/queries/delete', { body: { status: 'success', data: '' } }).as('deleteQuery');
            cy.window().then((win) => cy.stub(win, 'confirm').returns(true));

            cy.get('[data-testid="delete-saved-query"]').eq(1).click({ force: true });
            cy.wait('@deleteQuery').its('request.body')
                .should('match', /name="query_id"\s+7\s/)
                .and('match', /name="csrf_token"\s+test-token\s/);
            cy.get('@eventHandler').should('have.been.calledOnceWith', 7);
            cy.get('@displaySuccessMessage').should('have.been.calledOnce');
        });

        it('sends nothing when the user cancels', () => {
            cy.window().then((win) => {
                cy.stub(win, 'confirm').as('confirm').returns(false);
                cy.stub(win, 'fetch').as('fetch');
            });

            cy.get('[data-testid="delete-saved-query"]').eq(1).click({ force: true });
            cy.get('@confirm').should('have.been.calledOnce');
            cy.get('@fetch').should('not.have.been.called');
        });

        it('shows the server error and does not emit when the delete fails', () => {
            cy.intercept('POST', '/test/sql_toolbox/queries/delete', { body: { status: 'fail', message: 'Not the owner' } });
            cy.window().then((win) => cy.stub(win, 'confirm').returns(true));

            cy.get('[data-testid="delete-saved-query"]').eq(1).click({ force: true });
            cy.get('@displayErrorMessage').should('have.been.calledOnceWith', 'Error deleting query: Not the owner');
            cy.get('@eventHandler').should('not.have.been.called');
        });

        it('shows an error and does not emit when the request fails', () => {
            cy.intercept('POST', '/test/sql_toolbox/queries/delete', { statusCode: 500 });
            cy.window().then((win) => cy.stub(win, 'confirm').returns(true));

            cy.get('[data-testid="delete-saved-query"]').eq(1).click({ force: true });
            cy.get('@displayErrorMessage').should('have.been.calledOnceWith', 'Error deleting query: Error: Failed to delete query.');
            cy.get('@eventHandler').should('not.have.been.called');
        });
    });
});
