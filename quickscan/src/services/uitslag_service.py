from src import app_config


class UitslagService:

    @staticmethod
    def get_feasible_prompt(content):
        return app_config.prompt("haalbaarheid", content=content)
