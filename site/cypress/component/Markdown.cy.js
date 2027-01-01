import Markdown from '../../vue/src/components/Markdown.vue';

describe('Markdown', () => {
    describe('rendering and props', () => {
        it('renders inside a .markdown container without data-testid by default', () => {
            cy.mount(Markdown, {
                props: {
                    content: 'Hello Submitty',
                },
            });
            cy.get('.markdown')
                .should('exist')
                .and('contain.text', 'Hello Submitty')
                .and('not.have.attr', 'data-testid');
        });

        it('applies the optional testId prop as data-testid', () => {
            cy.mount(Markdown, {
                props: {
                    content: 'Hello Submitty',
                    testId: 'forum-markdown',
                },
            });

            cy.get('[data-testid="forum-markdown"]')
                .should('have.class', 'markdown')
                .and('contain.text', 'Hello Submitty');
        });

        it('renders empty content cleanly for empty, null, and undefined inputs', () => {
            for (const emptyValue of ['', null, undefined]) {
                cy.mount(Markdown, {
                    props: {
                        content: emptyValue,
                        testId: 'empty-markdown',
                    },
                });

                cy.get('[data-testid="empty-markdown"]').should('be.empty');
            }
        });

        it('updates rendered HTML reactively when the content prop changes', () => {
            cy.mount(Markdown, {
                props: {
                    content: 'Initial text',
                    testId: 'reactive-markdown',
                },
            }).then(({ wrapper }) => {
                cy.get('[data-testid="reactive-markdown"]')
                    .should('contain.text', 'Initial text')
                    .then(() => wrapper.setProps({ content: '**Updated text**' }));
                cy.get('[data-testid="reactive-markdown"] strong').should('have.text', 'Updated text');
            });
        });
    });

    describe('markdown formatting', () => {
        it('renders headings, emphasis, inline code, links, lists, blockquotes, and code blocks', () => {
            const content = [
                '# Heading 1',
                '## Heading 2',
                '',
                'Some **bold**, *italic*, and `inline_code` with a [Submitty](https://submitty.org) link.',
                '',
                '- Bullet A',
                '- Bullet B',
                '',
                '1. Step 1',
                '2. Step 2',
                '',
                '> Quoted note',
                '',
                '```js',
                'const answer = 42;',
                '```',
            ].join('\n');

            cy.mount(Markdown, {
                props: {
                    content,
                    testId: 'formatted-markdown',
                },
            });

            cy.get('[data-testid="formatted-markdown"]').within(() => {
                cy.get('h1').should('have.text', 'Heading 1');
                cy.get('h2').should('have.text', 'Heading 2');
                cy.get('strong').should('have.text', 'bold');
                cy.get('em').should('have.text', 'italic');
                cy.get('p code').should('have.text', 'inline_code');
                cy.get('a')
                    .should('have.text', 'Submitty')
                    .and('have.attr', 'href', 'https://submitty.org');
                cy.get('ul li').should('have.length', 2);
                cy.get('ol li').should('have.length', 2);
                cy.get('blockquote').should('contain.text', 'Quoted note');
                cy.get('pre code').should('contain.text', 'const answer = 42;');
            });
        });
    });

    describe('LaTeX math rendering', () => {
        it('renders display math using $$...$$', () => {
            cy.mount(Markdown, {
                props: {
                    content: '$$x^2 + y^2 = z^2$$',
                    testId: 'latex-dollar-display',
                },
            });

            cy.get('[data-testid="latex-dollar-display"] .katex-display .katex-html')
                .should('exist')
                .and('contain.text', 'x')
                .and('contain.text', 'z');
            cy.get('[data-testid="latex-dollar-display"]').should('not.contain.text', '$$');
        });

        it('renders display math using \\[...\\]', () => {
            cy.mount(Markdown, {
                props: {
                    content: '\\[a + b = c\\]',
                    testId: 'latex-bracket-display',
                },
            });

            cy.get('[data-testid="latex-bracket-display"] .katex-display .katex-html')
                .should('exist')
                .and('contain.text', 'a')
                .and('contain.text', 'c');
            cy.get('[data-testid="latex-bracket-display"]').should('not.contain.text', '\\[');
        });

        it('renders inline math using $...$', () => {
            cy.mount(Markdown, {
                props: {
                    content: 'Energy is $E = mc^2$ here.',
                    testId: 'latex-dollar-inline',
                },
            });

            cy.get('[data-testid="latex-dollar-inline"] .katex-html')
                .should('exist')
                .and('contain.text', 'E');
            cy.get('[data-testid="latex-dollar-inline"] .katex-display').should('not.exist');
            cy.get('[data-testid="latex-dollar-inline"]')
                .should('contain.text', 'Energy is')
                .and('not.contain.text', '$');
        });

        it('renders inline math using \\(...\\)', () => {
            cy.mount(Markdown, {
                props: {
                    content: 'Sum is \\(a + b\\) here.',
                    testId: 'latex-paren-inline',
                },
            });

            cy.get('[data-testid="latex-paren-inline"] .katex-html')
                .should('exist')
                .and('contain.text', 'a')
                .and('contain.text', 'b');
            cy.get('[data-testid="latex-paren-inline"] .katex-display').should('not.exist');
            cy.get('[data-testid="latex-paren-inline"]')
                .should('contain.text', 'Sum is')
                .and('not.contain.text', '\\(');
        });

        it('renders multiple inline math expressions separately', () => {
            cy.mount(Markdown, {
                props: {
                    content: 'Both $a$ and $b$ render.',
                    testId: 'latex-multiple',
                },
            });

            cy.get('[data-testid="latex-multiple"] .katex-html').should('have.length', 2);
            cy.get('[data-testid="latex-multiple"] .katex-html').eq(0).should('contain.text', 'a');
            cy.get('[data-testid="latex-multiple"] .katex-html').eq(1).should('contain.text', 'b');
        });

        it('leaves unmatched math delimiters as plain text', () => {
            cy.mount(Markdown, {
                props: {
                    content: 'Price is $5 only',
                    testId: 'latex-unmatched',
                },
            });

            cy.get('[data-testid="latex-unmatched"] .katex').should('not.exist');
            cy.get('[data-testid="latex-unmatched"]').should('contain.text', 'Price is $5 only');
        });
    });

    describe('HTML escaping and sanitization', () => {
        it('escapes raw HTML tags and special characters instead of rendering them', () => {
            cy.mount(Markdown, {
                props: {
                    content: '<script>alert("xss")</script>\n<div title="a & \'b\'">raw html</div>',
                    testId: 'escaped-html',
                },
            });

            cy.get('[data-testid="escaped-html"]').within(() => {
                cy.get('script').should('not.exist');
                cy.get('div[title]').should('not.exist');
            });
            cy.get('[data-testid="escaped-html"]')
                .should('contain.text', '<script>alert("xss")</script>')
                .and('contain.text', '<div title="a & \'b\'">raw html</div>');
        });

        it('sanitizes dangerous javascript: links via DOMPurify', () => {
            cy.mount(Markdown, {
                props: {
                    content: '[Click me](javascript:alert(1))',
                    testId: 'sanitized-link',
                },
            });

            cy.get('[data-testid="sanitized-link"] a')
                .should('have.text', 'Click me')
                .and('not.have.attr', 'href');
        });
    });
});
