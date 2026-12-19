import { buildUrl } from '../../support/utils';

describe('TA grading progress bar', () => {
    const openGradingPage = (gradeableId) => {
        cy.login('ta3');
        cy.visit(['sample', 'gradeable', gradeableId, 'grading', 'details']);
        cy.get('[data-testid="grade-button"]').first().invoke('attr', 'href').then((href) => cy.visit(href));
    };

    const expectProgress = (percent) => {
        cy.get('[data-testid="progress-bar"] progress').should('have.attr', 'value', String(percent));
    };

    it('only counts the grader\'s sections, unless the NULL section filter is on', () => {
        // ta3 grades registration sections 1 and 3.
        openGradingPage('grading_homework_pdf');
        expectProgress(45);

        cy.setCookie('include_null_section', 'include');
        cy.reload();
        expectProgress(50);
        cy.clearCookie('include_null_section');
    });

    it('counts components for on-time submissions', () => {
        openGradingPage('grading_homework_pdf');
        cy.setCookie('include_bad_submissions', 'include');
        cy.reload();
        // 28 graded components across 18 on-time submissions with 4 components each.
        expectProgress(38.9);
    });

    it('counts a late team only once, regardless of its number of members', () => {
        openGradingPage('grading_team_homework');
        cy.setCookie('include_bad_submissions', 'include');
        cy.reload();
        // Two of six teams are late. Three of the four remaining teams are graded.
        expectProgress(75);
    });

    describe('grade overrides', () => {
        const changeOverride = (action) => {
            cy.login('instructor');
            cy.window().then((win) => {
                cy.request({
                    method: 'POST',
                    url: buildUrl(['sample', 'grade_override', 'grading_homework_pdf', action]),
                    form: true,
                    body: { user_id: 'joness', marks: 5, csrf_token: win.csrfToken },
                }).then(({ body }) => {
                    const result = typeof body === 'string' ? JSON.parse(body) : body;
                    expect(result.status).to.equal('success');
                });
            });
            cy.logout();
        };

        afterEach(() => {
            cy.logout();
            changeOverride('delete');
        });

        it('ignores an override for a student outside the assigned sections', () => {
            // joness has an active submission in section 2.
            changeOverride('update');
            openGradingPage('grading_homework_pdf');
            cy.setCookie('include_grade_override', 'include');
            cy.reload();
            expectProgress(45);
        });
    });
});
