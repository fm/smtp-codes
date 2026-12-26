# Welcome to smtp.codes

We created this guide to help you understand what the SMTP codes that various email servers respond with. This is super useful when troubleshooting email delivery and a tool every email marketer, deliverability person or email engineer should have in their tool kit.

## Contribute

Ran into an SMTP code that wasn't very helpful and you figured out what it means? or maybe you work for an email provicer and want to contribute the codes your services returns so you can decrease your support volume? We'd love to help you document them! 

If you plan on making additions or edits to existing SMTP responses, you’ll need to fork the repo and [submit a pull request](https://help.github.com/en/articles/creating-a-pull-request). All of the data is stored as JSON in the [/data](https://github.com/fm/smtp-codes/tree/main/data) folder. We recommend you run your changes through a [JSON linter](https://jsonlint.com) before commiting.

Feel free to [file an issue](https://github.com/fm/smtp-codes/issues/new) if you don’t feel like dealing with code. If you do not have a GitHub account, you can also submit them via email at [submit@smtp.codes](mailto:submit@smtp.codes?subject=New%20code%20submission&body=Full%20SMTP%20response%3A%0AEmail%20provider%2Fserver%20returning%20the%20code%3A%0AAny%20other%20details%3A)

## Deployment
The site is hosted on [Neato](https://neato.pub). On every push to `main` that touches `data/`, `build/` or `site/`, an Action runs `build/build.php`, which turns the JSON into a Neato site (pages in `content/`, the template in `templates/`). The Action then pushes that to the site's Neato Git repo, and Neato publishes it.

To preview locally, run `php build/build.php` to generate the site into `neato-out/`. Then build it with [Neato](https://source.tube/neatnik/neato) (`php path/to/neato.php neato-out`) and open `neato-out/published/`.

The pages in Neato are generated, so make changes here rather than in Neato's editor, or they'll be overwritten on the next deploy.

## Issues & Comments
Feel free to contact us if you encounter any issues. Please leave all comments, bugs, requests and issues on the Issues page. If you do not have a GitHub account, you are welcome to send your feedback via email to [feedback@smtp.codes](mailto:feedback@smtp.codes)

## License
smtp.codes is licensed under the MIT license. Please refer to the [LICENSE](https://github.com/fm/smtp-codes/blob/main/LICENSE) for more information.

## Acknowledgements
We'd like to thank the ActiveCampaign Postmark team for spear-heading the initiative with SMTP Field Manual, from where we based the initial scope for this project.