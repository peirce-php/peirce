<?php

declare(strict_types=1);

$g_title = 'Styleguide';
$g_description = 'Every semantic HTML element, styled by default without classes.';
?>
<hgroup>
    <h1>Styleguide</h1>
    <p>Every semantic element styled by default, without classes. Development only (D31).</p>
</hgroup>

<section>
    <h2>htmx</h2>
    <p>A partial request: the server sends only the fragment of <code>/htmx</code>, without the layout.</p>
    <button hx-get="/htmx" hx-target="#htmx-demo">Load a fragment</button>
    <output id="htmx-demo"></output>
</section>

<fieldset>
    <legend>Theme</legend>
    <label><input type="radio" name="theme" value="auto" checked> Auto</label>
    <label><input type="radio" name="theme" value="light"> Light</label>
    <label><input type="radio" name="theme" value="dark"> Dark</label>
</fieldset>

<section>
    <h2>Typography</h2>
    <h1>Heading 1</h1>
    <h2>Heading 2</h2>
    <h3>Heading 3</h3>
    <h4>Heading 4</h4>
    <h5>Heading 5</h5>
    <h6>Heading 6</h6>

    <p>
        A paragraph with a <a href="#">link</a>, <strong>strong</strong>, <em>emphasis</em>,
        <small>small</small>, <mark>mark</mark>, <abbr title="Abbreviation">abbr</abbr>,
        <ins>inserted</ins>, <del>deleted</del>, <code>inline code</code>, <kbd>Ctrl</kbd> + <kbd>K</kbd>,
        H<sub>2</sub>O, E = mc<sup>2</sup> and a <span data-tooltip="Hello!">tooltip</span>.
    </p>

    <blockquote>
        Simplicity is prerequisite for reliability.
        <footer><cite>— Edsger W. Dijkstra</cite></footer>
    </blockquote>

    <ul>
        <li>Unordered item</li>
        <li>Unordered item
            <ul>
                <li>Nested item</li>
                <li>Nested item</li>
            </ul>
        </li>
    </ul>

    <ol>
        <li>Ordered item</li>
        <li>Ordered item</li>
    </ol>

    <dl>
        <dt>Term</dt>
        <dd>Definition of the term.</dd>
        <dt>Another term</dt>
        <dd>Another definition.</dd>
    </dl>

    <pre><code>&lt;?php
echo 'Hello, world!';</code></pre>

    <hr>
</section>

<section>
    <h2>Navigation</h2>
    <nav aria-label="Example: anonymous visitor">
        <a href="/">Home</a>
        <a href="/auth/register">Register</a>
        <a href="/auth/login">Log in</a>
    </nav>
    <nav aria-label="Example: logged-in user">
        <a href="/">Home</a>
        <span>Hello, ada@example.com</span>
        <form method="post" action="/auth/logout">
            <?= csrf_field($g_session) ?>
            <button data-variant="secondary outline">Log out</button>
        </form>
    </nav>
    <p>
        Sidebar layout: a <code>&lt;body&gt;</code> with an <code>&lt;aside&gt;&lt;nav&gt;</code> between header and main
        becomes two columns (one on narrow screens). It is a page layout, so it cannot be shown here: see the dashboard.
    </p>
</section>

<section>
    <h2>Buttons</h2>
    <p>
        <button>Primary</button>
        <button data-variant="secondary">Secondary</button>
        <button data-variant="contrast">Contrast</button>
        <button type="reset">Reset</button>
    </p>
    <p>
        <button data-variant="outline">Outline</button>
        <button data-variant="secondary outline">Secondary outline</button>
        <button data-variant="contrast outline">Contrast outline</button>
        <a href="#" role="button">Link as button</a>
    </p>
    <p>
        <button disabled>Disabled</button>
        <button aria-busy="true">Loading</button>
        <button data-tooltip="Tooltip on a button">Tooltip</button>
        <input type="submit" value="Input submit">
    </p>
</section>

<section>
    <h2>Flash messages</h2>
    <p role="status" data-variant="info">Your draft was saved.</p>
    <p role="status" data-variant="success">Your password was changed.</p>
    <p role="status" data-variant="danger">The post could not be published.</p>
</section>

<section>
    <h2>Forms</h2>
    <form method="post">
        <?= csrf_field($g_session) ?>
        <label for="name">Name</label>
        <input id="name" name="name" placeholder="Jane Doe">

        <label>
            Email (label wrapping input)
            <input type="email" name="email" placeholder="jane@example.com" required>
        </label>

        <label for="valid">Valid field</label>
        <input id="valid" value="Looks good" aria-invalid="false">
        <small>This value is valid.</small>

        <label for="invalid">Invalid field</label>
        <input id="invalid" value="Wrong" aria-invalid="true">
        <small>This value is not valid.</small>

        <label for="helper">With helper text</label>
        <input id="helper">
        <small>We'll never share it.</small>

        <label for="select">Select</label>
        <select id="select">
            <option>First option</option>
            <option>Second option</option>
        </select>

        <label for="message">Textarea</label>
        <textarea id="message" placeholder="Write something…"></textarea>

        <label for="search">Search</label>
        <input id="search" type="search" placeholder="Search…">

        <label for="date">Date</label>
        <input id="date" type="date">

        <label for="range">Range</label>
        <input id="range" type="range">

        <label for="color">Color</label>
        <input id="color" type="color" value="#2563eb">

        <label for="file">File</label>
        <input id="file" type="file">

        <label for="disabled">Disabled</label>
        <input id="disabled" value="Disabled" disabled>

        <fieldset>
            <legend>Checkboxes</legend>
            <label><input type="checkbox" checked> Checked</label>
            <label><input type="checkbox"> Unchecked</label>
            <label><input type="checkbox" disabled> Disabled</label>
        </fieldset>

        <fieldset>
            <legend>Radios</legend>
            <label><input type="radio" name="r" checked> First</label>
            <label><input type="radio" name="r"> Second</label>
        </fieldset>

        <fieldset>
            <legend>Switches</legend>
            <label><input type="checkbox" role="switch" checked> On</label>
            <label><input type="checkbox" role="switch"> Off</label>
        </fieldset>

        <label for="group">Input group</label>
        <div role="group">
            <input id="group" type="email" placeholder="Your email">
            <button>Subscribe</button>
        </div>

        <button type="submit">Submit</button>
        <button type="reset">Reset</button>
    </form>
</section>

<section>
    <h2>Table</h2>
    <figure>
        <table>
            <caption>Monthly sales</caption>
            <thead>
                <tr>
                    <th>Month</th>
                    <th>Orders</th>
                    <th>Revenue</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>January</td>
                    <td>120</td>
                    <td>€ 4,320.00</td>
                </tr>
                <tr>
                    <td>February</td>
                    <td>98</td>
                    <td>€ 3,528.00</td>
                </tr>
            </tbody>
            <tfoot>
                <tr>
                    <th>Total</th>
                    <td>218</td>
                    <td>€ 7,848.00</td>
                </tr>
            </tfoot>
        </table>
    </figure>
</section>

<section>
    <h2>Article</h2>
    <article>
        <header><strong>Card header</strong></header>
        <p>An article is rendered as a card, with optional header and footer.</p>
        <footer><small>Card footer</small></footer>
    </article>
</section>

<section>
    <h2>Accordion</h2>
    <details>
        <summary>First item</summary>
        <p>Content of the first item.</p>
    </details>
    <details open>
        <summary>Second item (open)</summary>
        <p>Content of the second item.</p>
    </details>
</section>

<section>
    <h2>Progress &amp; meter</h2>
    <progress value="60" max="100"></progress>
    <progress></progress>
    <meter value="0.7"></meter>
</section>

<section>
    <h2>Loading</h2>
    <p aria-busy="true">Loading content…</p>
</section>

<section>
    <h2>Dialog</h2>
    <button type="button" commandfor="demo-dialog" command="show-modal">Open dialog</button>

    <dialog id="demo-dialog">
        <article>
            <header><strong>Confirm</strong></header>
            <p>Are you sure you want to continue?</p>
            <footer>
                <form method="dialog">
                    <button data-variant="secondary">Cancel</button>
                    <button>Confirm</button>
                </form>
            </footer>
        </article>
    </dialog>
</section>
