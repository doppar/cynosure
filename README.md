<p align="center">
    <a href="https://doppar.com" target="_blank">
        <img src="https://raw.githubusercontent.com/doppar/doppar/7138fb0e72cd55256769be6947df3ac48c300700/public/logo.png" width="400">
    </a>
</p>

<p align="center">
<a href="https://github.com/doppar/cynosure/actions/workflows/tests.yml"><img src="https://github.com/doppar/cynosure/actions/workflows/tests.yml/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/doppar/cynosure"><img src="https://img.shields.io/packagist/dt/doppar/cynosure" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/doppar/cynosure"><img src="https://img.shields.io/packagist/v/doppar/cynosure" alt="Latest Stable Version"></a>
<a href="https://github.com/doppar/cynosure/blob/HEAD/LICENSE.md"><img src="https://img.shields.io/github/license/doppar/cynosure" alt="License"></a>
</p>

## About Doppar Cynosure

Doppar Cynosure is a dashboard for the Doppar queue. It shows how many jobs run and fail, how long they take, how long they wait, and what every worker is doing. You can read the error of a failed job, retry or delete it, pause or clear a queue, and restart the workers from the browser.

Access is controlled by two Guard abilities, and nobody can open the dashboard until your application defines them. Cynosure sends an email or a chat message when a queue becomes slow, when jobs keep failing, or when no worker is running. It works with the database and Redis queue connections, saves its numbers in small batches so that busy workers stay fast, and needs no Node.js or build step.

## Documentation

Read the documentation from doppar official site [Doppar Cynosure](https://doppar.com/versions/4.x/doppar-cynosure)

---

## Contributing

Thank you for considering contributing to the Doppar framework! The contribution guide can be found in the [Doppar documentation](https://doppar.com/versions/4.x/contributions).

## Code of Conduct

In order to ensure that the Doppar community is welcoming to all, please review and abide by the [Code of Conduct](https://doppar.com/versions/4.x/contributions#code-of-conduct).

## Security Vulnerabilities

Please review [our security policy](https://github.com/doppar/framework/security/policy) on how to report security vulnerabilities.

## License

The Doppar framework is open-sourced software licensed under the [MIT license](LICENSE.md).
