using TaskBoard.Data;
using TaskBoard.Models;
using TaskBoard.Services;

var builder = WebApplication.CreateBuilder(args);
builder.Services.AddSingleton<ITaskRepository, TaskRepository>();
builder.Services.AddScoped<TaskService>();
var app = builder.Build();
app.MapGet("/health", () => "ok");
app.Run();
