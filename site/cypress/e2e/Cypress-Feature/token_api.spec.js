import { getApiKey } from '../../support/utils';

describe('Tests API token validation', () => {
    const checkToken = (headers) => cy.request({
        method: 'GET',
        url: `${Cypress.config('baseUrl')}/api/token`,
        headers,
        failOnStatusCode: false,
    });

    it('Should return the user id for a valid token', () => {
        getApiKey('instructor', 'instructor').then((key) => {
            checkToken({ Authorization: key }).then((response) => {
                expect(response.status).to.eql(200);
                expect(response.body.status).to.eql('success');
                expect(response.body.data.user_id).to.eql('instructor');
            });
        });
    });

    it('Should return 401 for an invalid token', () => {
        checkToken({ Authorization: 'a.b.c' }).its('status').should('eql', 401);
    });

    it('Should return 401 for a missing token', () => {
        checkToken({}).its('status').should('eql', 401);
    });
});
