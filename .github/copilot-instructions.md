# AI instructions for the URL data connector

This package contains the `exface.UrlDataConnector` app, which adds support to use web services and web pages as data sources in the ExFace no-code platform (also called Power UI in its enterprise version). 

The package provides a set of connectors and query builders for typical web APIs, making it easy to integrate them into apps. Its classes and interfaces also server as base for more specific connectors and custom implementations.

## The platform

The platform core is available in `vendor/exface/core`. All [core instructions](../../../exface/core/.github/copilot-instructions.md) apply to this package as well!

Always follow our [PHP](../../../exface/Core/Docs/developer_docs/code_conventions/PHP/Conventions.md) guidelines when writing code.

## Documentation

Documentation for this app is available in the `Docs` folder. This documentation is primarily for app designers. All 
developer-oriented docs need to be placed in `Docs/Development`. Keep it up to date. Always follow the 
[core documentation instructions](../../../exface/core/.github/instructions/documentation.instructions.md).

## Global rules

- When adding classes and methods or making significant code changes, always run the Core "Workbench code reviewer" agent, fix findings and run it again to make sure your code fits our standards.