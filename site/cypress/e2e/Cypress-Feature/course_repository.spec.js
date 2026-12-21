describe('Test the Course Repository section of Course Settings', () => {
    // Leave the course as it was found: these settings persist in course.json
    // and a value left behind would change what a later pull would run with.
    const resetRepositorySettings = () => {
        cy.get('[data-testid="course-repo-url"]').clear();
        cy.get('[data-testid="course-repo-url"]').blur();
        cy.get('[data-testid="course-repo-branch"]').clear();
        cy.get('[data-testid="course-repo-branch"]').type('main');
        cy.get('[data-testid="course-repo-branch"]').blur();
        cy.get('[data-testid="course-repo-subdirectory"]').clear();
        cy.get('[data-testid="course-repo-subdirectory"]').blur();
    };

    const setField = (testid, value) => {
        cy.get(`[data-testid="${testid}"]`).clear();
        cy.get(`[data-testid="${testid}"]`).type(value);
        cy.get(`[data-testid="${testid}"]`).blur();
    };

    beforeEach(() => {
        cy.login();
        cy.visit(['sample', 'config']);
        resetRepositorySettings();
    });

    after(() => {
        cy.login();
        cy.visit(['sample', 'config']);
        resetRepositorySettings();
    });

    it('shows the repository fields and the pull control', () => {
        cy.get('[data-testid="course-repo-url"]').should('be.visible');
        cy.get('[data-testid="course-repo-branch"]').should('have.value', 'main');
        cy.get('[data-testid="course-repo-subdirectory"]').should('be.visible');
        cy.get('[data-testid="pull-course-repository"]').should('be.enabled');
    });

    it('saves a valid repository URL and keeps it across a reload', () => {
        setField('course-repo-url', 'https://example.com/course.git');
        cy.visit(['sample', 'config']);
        cy.get('[data-testid="course-repo-url"]').should('have.value', 'https://example.com/course.git');
    });

    it('refuses a repository URL whose transport is not allowed', () => {
        // A local transport would let the daemon read a path on the server.
        setField('course-repo-url', 'file:///etc');
        cy.visit(['sample', 'config']);
        cy.get('[data-testid="course-repo-url"]').should('have.value', '');
    });

    it('refuses a repository URL that reads as a git option', () => {
        setField('course-repo-url', '--upload-pack=x');
        cy.visit(['sample', 'config']);
        cy.get('[data-testid="course-repo-url"]').should('have.value', '');
    });

    it('refuses a branch and a subdirectory that climb out of the checkout', () => {
        setField('course-repo-branch', '../evil');
        setField('course-repo-subdirectory', '../../etc');
        cy.visit(['sample', 'config']);
        cy.get('[data-testid="course-repo-branch"]').should('have.value', 'main');
        cy.get('[data-testid="course-repo-subdirectory"]').should('have.value', '');
    });

    it('refuses to pull before a repository URL is set', () => {
        const alerts = [];
        cy.on('window:alert', (text) => {
            alerts.push(text);
        });

        cy.get('[data-testid="pull-course-repository"]').click();
        cy.wrap(alerts).should('deep.equal', ['Set a Course Repository URL before pulling']);
        // A refused pull must leave the button usable rather than stuck.
        cy.get('[data-testid="pull-course-repository"]').should('be.enabled');
    });
});
