describe('Test the Course Repository section of Course Settings', () => {
    // Each field autosaves with a POST on change. Wait for that POST before
    // navigating, or a reload can read the old value and the assertion passes
    // or fails for the wrong reason.
    const saveField = (testid, value) => {
        cy.intercept('POST', '**/config').as('saveConfig');
        cy.get(`[data-testid="${testid}"]`).clear();
        if (value !== '') {
            cy.get(`[data-testid="${testid}"]`).type(value);
        }
        cy.get(`[data-testid="${testid}"]`).blur();
        cy.wait('@saveConfig');
    };

    // No change event means no POST, so only edit a field that differs;
    // waiting unconditionally would hang on an already-default field.
    const resetField = (testid, value) => {
        cy.get(`[data-testid="${testid}"]`).then(($field) => {
            if ($field.val() === value) {
                return;
            }
            saveField(testid, value);
        });
    };

    // These settings persist in course.json, so a value left behind would
    // change what a later pull would run with.
    const resetRepositorySettings = () => {
        resetField('course-repo-url', '');
        resetField('course-repo-branch', 'main');
        resetField('course-repo-subdirectory', '');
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
        const alerts = [];
        cy.on('window:alert', (text) => {
            alerts.push(text);
        });

        saveField('course-repo-url', 'https://example.com/course.git');
        // A rejected save alerts, so no alert means the value was accepted.
        cy.wrap(alerts).should('be.empty');
        cy.visit(['sample', 'config']);
        cy.get('[data-testid="course-repo-url"]').should('have.value', 'https://example.com/course.git');
    });

    it('refuses a repository URL whose transport is not allowed', () => {
        const alerts = [];
        cy.on('window:alert', (text) => {
            alerts.push(text);
        });

        // A local transport would let the daemon read a path on the server.
        saveField('course-repo-url', 'file:///etc');
        // The alert proves validation ran, rather than the field merely
        // still holding its default.
        cy.wrap(alerts).should('have.length', 1);
        cy.wrap(alerts).its(0).should('contain', 'Repository URL must start with');
        cy.visit(['sample', 'config']);
        cy.get('[data-testid="course-repo-url"]').should('have.value', '');
    });

    it('refuses a repository URL that reads as a git option', () => {
        const alerts = [];
        cy.on('window:alert', (text) => {
            alerts.push(text);
        });

        saveField('course-repo-url', '--upload-pack=x');
        cy.wrap(alerts).should('have.length', 1);
        cy.visit(['sample', 'config']);
        cy.get('[data-testid="course-repo-url"]').should('have.value', '');
    });

    it('refuses a branch that climbs out of the checkout', () => {
        const alerts = [];
        cy.on('window:alert', (text) => {
            alerts.push(text);
        });

        saveField('course-repo-branch', '../evil');
        cy.wrap(alerts).should('have.length', 1);
        cy.wrap(alerts).its(0).should('contain', 'Invalid repository branch name');
        cy.visit(['sample', 'config']);
        cy.get('[data-testid="course-repo-branch"]').should('have.value', 'main');
    });

    it('refuses a subdirectory that climbs out of the checkout', () => {
        const alerts = [];
        cy.on('window:alert', (text) => {
            alerts.push(text);
        });

        saveField('course-repo-subdirectory', '../../etc');
        cy.wrap(alerts).should('have.length', 1);
        cy.wrap(alerts).its(0).should('contain', '".."');
        cy.visit(['sample', 'config']);
        cy.get('[data-testid="course-repo-subdirectory"]').should('have.value', '');
    });

    it('refuses to pull before a repository URL is set', () => {
        const alerts = [];
        cy.on('window:alert', (text) => {
            alerts.push(text);
        });

        cy.intercept('POST', '**/config/course_repository/pull').as('pullRepo');
        cy.get('[data-testid="pull-course-repository"]').click();
        cy.wait('@pullRepo');
        cy.wrap(alerts).should('deep.equal', ['Set a Course Repository URL before pulling']);
        // A refused pull must leave the button usable rather than stuck.
        cy.get('[data-testid="pull-course-repository"]').should('be.enabled');
    });
});
