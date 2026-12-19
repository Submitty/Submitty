import { buildUrl } from '../../support/utils';

describe('TA grading progress bar', () => {
    const openGradingPage = (gradeableId, badSubmissions) => {
        cy.login('ta3');
        if (badSubmissions) {
            cy.setCookie('include_bad_submissions', badSubmissions);
        }
        cy.visit(['sample', 'gradeable', gradeableId, 'grading', 'details']);
        cy.get('[data-testid="grade-button"]').first().invoke('attr', 'href').then((href) => cy.visit(href));
    };

    const expectProgress = (percent) => {
        cy.get('[data-testid="progress-bar"] progress').should('have.attr', 'value', String(percent));
    };

    it('only counts the grader\'s sections, unless the NULL section filter is on', () => {
        // ta3 grades registration sections 1 and 3.
        openGradingPage('grading_homework_pdf');
        // By default, only on-time submissions count.
        expectProgress(38.9);
        cy.setCookie('include_null_section', 'include');
        cy.reload();
        expectProgress(47.6);

        cy.setCookie('include_bad_submissions', 'include');
        cy.reload();
        expectProgress(50);
        cy.clearCookie('include_null_section');
        cy.reload();
        expectProgress(45);
    });

    it('includes late submissions only when requested for individual gradeables', () => {
        openGradingPage('grading_homework_pdf', 'omit');
        // 28 of 72 on-time components, then 36 of 80 overall.
        expectProgress(38.9);
        cy.setCookie('include_bad_submissions', 'include');
        cy.reload();
        expectProgress(45);
    });

    it('includes late teams only when requested, counting each team once', () => {
        openGradingPage('grading_team_homework', 'omit');
        // Three of four on-time teams are graded, and five of six overall.
        expectProgress(75);
        cy.setCookie('include_bad_submissions', 'include');
        cy.reload();
        expectProgress(83.3);
    });

    describe('grade overrides', () => {
        let studentId;
        const changeOverride = (action) => {
            cy.login('instructor');
            cy.window().then((win) => {
                cy.request({
                    method: 'POST',
                    url: buildUrl(['sample', 'grade_override', 'grading_homework_pdf', action]),
                    form: true,
                    body: { user_id: studentId, marks: 5, csrf_token: win.csrfToken },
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
            studentId = 'joness'; // Active submission in section 2.
            changeOverride('update');
            openGradingPage('grading_homework_pdf', 'include');
            cy.setCookie('include_grade_override', 'include');
            cy.reload();
            expectProgress(45);
        });

        it('counts a late override only when both filters include it', () => {
            studentId = 'hartme'; // Late NULL-section submission with no rubric grades.
            changeOverride('update');
            openGradingPage('grading_homework_pdf', 'omit');
            cy.setCookie('include_null_section', 'include');
            cy.setCookie('include_grade_override', 'include');
            cy.reload();
            expectProgress(47.6);

            cy.setCookie('include_bad_submissions', 'include');
            cy.reload();
            // The override adds four graded components to the original 92 of 184.
            expectProgress(52.2);
            cy.setCookie('include_grade_override', 'omit');
            cy.reload();
            expectProgress(50);
        });
    });
});
