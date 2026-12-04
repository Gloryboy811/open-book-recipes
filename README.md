# Open Book Recipes

An open source recipe book plugin for Wordpress.


# Installation

Zip all the files in the repository. In your Wordpress admin, navigate to the plugins screen. Click 'Add New' and then 'Upload Plugin'. Select the zip file that was created earlier and press 'Install Now'.

# Usage

After installation you will see a 'Recipe Book' item in your menu. Click that to start adding a recipe.

## Adding a new Recipe

Add a title to your recipe.

### Recipe Details

Here you will add meta details, such as Prep time, Cook time, servings and niutritional information.

### Recipe Content

Here is where the main recipe content is. You will notice a tabbed section with 'Main' as the first header. Each tab represents a component of the recipe. (ie Batter, icing)
You may click the title of the tab (ie Main) and rename it to whatever you please. You can also click the '+' button to add extra components.

![Ingredients](https://github.com/Gloryboy811/open-book-recipes/blob/main/screenshots/ingredients.JPG?raw=true)

In each tab, you will see a list of ingredients specific to that component. 

Amount is borken into 2 items, the first would be the quantity (ie 2 or 1) and the second is the measurement of that quantity (ie Tbsp, ml, g).

Ingredient will be the name of the ingredient. (ie Sugar)

Notes is where you can add a small note to the way the ingredient should be prepared. (ie Grated, diced)

#### Recipe Instructions

Here you will add the directions for the recipe. Keep each step seperate. Click the '+ Add New Step' to add a new item. Click the small '-' on the right of the textarea to remove a step.

![Recipe steps](https://github.com/Gloryboy811/open-book-recipes/blob/main/screenshots/steps.JPG?raw=true)

#### Recipe Notes

This is where you can add notes to the end of the recipe. 


### Excerpt
This is a short description that will show on the list page for your recipes.

### Meta tags / Categories

On the right you will see section for Meal Types and Cuisines. Add tags here to group similar recipes.
Meal types could be 'Dinner', 'Lunch' etc.
Cuisines could be 'Mexican', 'Italian' etc.

### Images

The main image for you recipe and for the list of recipes will be the feature Image.
The Recipe Gallery section on the right of the screen will hold additional images. (Best use about 4).


# Settings (Alpha)
 In the Recipe Book menu item on the side, you will see a settings item.
 
 Choose between three recipe layouts: Basic, Modern and Cookbook. Modern is a clean, mobile-first layout. Cookbook uses a warm editorial design with bold typography, photo-led sections and a two-column ingredients layout on larger screens.
 
 Archive Card Style controls how recipes appear on the archive page. Accent colours and custom CSS can be used to customise the layouts.
 
# Frontend (Alpha)
 
The frontend of the site is usable but currently not a finalised section.

## AI / REST API integration

The plugin provides an authenticated recipe creation endpoint at `POST /wp-json/open-book-recipes/v1/recipes`. It uses the shared recipe persistence service and defaults new recipes to drafts. See [the REST API guide](docs/recipe-rest-api.md) for authentication, permissions, the JSON schema and examples.

## MCP integration

A standalone PHP Streamable HTTP MCP adapter is included for shared hosting such as Cloud86. It delegates recipe creation to the authenticated REST API. See [the MCP server deployment guide](mcp-server/README.md).

# Developer Information
This is a project that I worked on for personal use. I do not have time for much further development at this time so I decided that letting it become an open source plugin would be a good option. 

Please support the development by adding your own updates and features to this.

## Allowances
You may use this for whatever reason you want. If you are using this to make an income and feel that this plugin has helped you then please consider donating to me.

[![Donate](https://img.shields.io/badge/Donate-PayPal-green.svg)](https://www.paypal.com/donate?business=7GVCA3RM7Q9TE&item_name=To+help+people+with+code.&currency_code=USD)

## Restrictions
You may not sell this code or any part of this code. This plugin is my property.

